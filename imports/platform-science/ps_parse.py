#!/usr/bin/env python3
"""
ps_parse.py -- turns raw Platform Science messages (dbo.PSRawMessage) into
parsed tables. Used by ps_consumer.py every PARSE_EVERY_SEC seconds, and can
be run by hand.

Parsers so far (com.mobility.transportation.apiservices. ...):
  instinctinspections.create.v1  -> dbo.PSInspection (one row per inspection)
                                    dbo.PSInspectionDefect (one row per found defect)
                                    dbo.PSInspectionRepair (each defect's repair history)
  instinctinspections.update.v1  -> same tables; a full new copy of the inspection,
                                    replaces the stored one when it is newer
  instinctinspections.repair.update.v1
                                 -> dbo.PSInspectionRepairEvent (one row per defect
                                    status change; see vPSInspectionDefectStatus)
  dutystatus.add / .delete, pcymchange.add / .delete, intermediatelog.add
                                 -> dbo.PSDutyStatus (+ dbo.PSDutyAnnotation for annotations[])
  annotation.add                 -> dbo.PSDutyAnnotation
  logininitiated.add, login.add, logout.add
                                 -> dbo.PSLogin
                                    (2026-11-03, queues int.1 / int.7; sql/12)
  availability.v1                -> dbo.PSDriverAvailability (+ RuleSet, DailyTime), current only
  violations.add / .delete, violations.probable.add / .update / .delete
                                 -> dbo.PSViolationEvent, PSViolation, PSViolationRange
                                    (2026-11-04, queues int.8 / int.2; sql/14)
  vehicleposition.update.v1      -> dbo.PSVehiclePosition (+ PSVehiclePositionDay); identical
                                    stationary runs kept as first + last point
                                    (POSITION_COLLAPSE_SAME)   (2026-11-04, int.17; sql/16, 21)

Every other event type is left at Processed = 0 until a parser is added,
so nothing is lost and it is picked up automatically once one exists.

Run by hand (same settings as the service):
  sudo -u psconsumer bash -c 'set -a; . /etc/ps-consumer/env; set +a; \
      /opt/ps-consumer/venv/bin/python /opt/ps-consumer/ps_parse.py'
  ... ps_parse.py --retry-errors   # put Processed = 2 rows back to 0 first
  ... ps_parse.py --test FILE.json # parse one message file, print the rows, write nothing
"""

import json
import os
import re
import sys
from datetime import datetime, timedelta, timezone

try:
    from zoneinfo import ZoneInfo          # Python 3.9+
    LOCAL_TZ = ZoneInfo(os.environ.get("LOCAL_TIMEZONE", "America/Toronto"))
except Exception:                          # Python 3.8 or no tz data: local columns stay NULL
    LOCAL_TZ = None

INSPECTION_CREATE = "com.mobility.transportation.apiservices.instinctinspections.create.v1"

BATCH_SIZE = int(os.environ.get("PARSE_BATCH", "500"))


class ParseError(Exception):
    """The message can't be turned into rows (missing / malformed fields)."""


# --------------------------------------------------------------------------
# Value helpers
# --------------------------------------------------------------------------
_TS = re.compile(r"^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2}):(\d{2})(?:\.(\d+))?(Z|[+-]\d{2}:?\d{2})?$")


def utc_time(value):
    """'2025-05-28T14:38:10.3385067Z' -> naive UTC datetime (ms precision). None if blank."""
    if value in (None, ""):
        return None
    m = _TS.match(str(value).strip())
    if not m:
        raise ParseError("Bad timestamp: %r" % (value,))
    y, mo, d, h, mi, s, frac, tz = m.groups()
    micro = int((frac or "0")[:6].ljust(6, "0"))
    dt = datetime(int(y), int(mo), int(d), int(h), int(mi), int(s), micro)
    if tz and tz != "Z":
        sign = 1 if tz[0] == "+" else -1
        tz = tz[1:].replace(":", "")
        dt = dt - sign * timedelta(hours=int(tz[:2]), minutes=int(tz[2:]))
    return dt.replace(microsecond=(dt.microsecond // 1000) * 1000)


def local_time(utc_dt):
    if utc_dt is None or LOCAL_TZ is None:
        return None
    return utc_dt.replace(tzinfo=timezone.utc).astimezone(LOCAL_TZ).replace(tzinfo=None)


def text(value, length):
    if value is None:
        return None
    v = str(value)
    return v if len(v) <= length else v[:length]


def place(value, length):
    """City names as typed or sent: '.Prescott', ' prescott ', 'PRESCOTT' -> 'Prescott'.
    Strips leading / trailing punctuation and spaces, collapses inner spaces, and
    title-cases a name that is all lower or all upper case (2026-11-03)."""
    if value is None:
        return None
    v = re.sub(r"\s+", " ", str(value))
    v = re.sub(r"^[^0-9A-Za-z\u00C0-\u024F]+|[^0-9A-Za-z\u00C0-\u024F)]+$", "", v)
    if not v:
        return None
    if v == v.lower() or v == v.upper():
        v = " ".join(w[:1].upper() + w[1:].lower() for w in v.split(" "))
    return v[:length]


def flag(value):
    if value is None or value == "":
        return None
    if isinstance(value, bool):
        return 1 if value else 0
    return 1 if str(value).strip().lower() in ("true", "1", "yes") else 0


def number(value, as_int=False):
    if value is None or value == "":
        return None
    try:
        f = float(value)
    except (TypeError, ValueError):
        return None
    return int(f) if as_int else f


def obj(d, key):
    v = d.get(key) if isinstance(d, dict) else None
    return v if isinstance(v, dict) else {}


def arr(d, key):
    v = d.get(key) if isinstance(d, dict) else None
    return v if isinstance(v, list) else []


# --------------------------------------------------------------------------
# Inspection Create -> rows
# --------------------------------------------------------------------------
INSPECTION_COLUMNS = [
    "InspectionID", "EventID", "PSRawMessageID", "EventTimeUTC", "OrgID", "Package", "ChecklistID",
    "ChecklistName", "InspectionMoment", "InspectionStartUTC", "InspectionEndUTC", "InspectionStartLocal",
    "InspectionEndLocal", "InspectionDate", "DurationSeconds", "IsSafe", "RepairStatus", "NumberOfDefects",
    "NumberOfMajorDefects", "NumberOfMinorDefects", "NumberOfUnspecifiedDefects", "EquipmentID",
    "EquipmentType", "Jurisdiction", "LicensePlate", "VIN", "OdometerReading", "OdometerUOM",
    "IsInOrganization", "PreviousAsset", "InspectorID", "InspectorUsername", "InspectorFirstName",
    "InspectorLastName", "InspectorType", "DriverID", "DriverUsername", "DriverFirstName", "DriverLastName",
    "Latitude", "Longitude", "City", "StateOrProvince", "OrgUnitID", "OrgUnitName", "OrgUnitCount",
    "AnnotationCount", "AssetChangeCount", "DvirProvider", "ProviderInstance",
]
DEFECT_COLUMNS = [
    "InspectionID", "DefectID", "OriginalInspectionID", "ComponentID", "ComponentName", "Description", "Comment", "Status", "Active",
    "IsMajor", "FoundAtUTC", "FoundAtLocal", "AckUserName", "AckFirstName", "AckLastName", "AckIsRepaired",
    "AckTimestampUTC", "MediaCount", "FirstMediaURL", "RepairHistoryCount",
]
REPAIR_COLUMNS = [
    "InspectionID", "DefectID", "Seq", "RepairType", "Status", "Comment", "UpdatedAtUTC", "UpdatedAtLocal",
    "UpdatedBy", "UserName", "UserRole", "IsThirdPartyUpdate", "RepairOrder",
]


def parse_inspection(doc, raw_id):
    """Returns (inspection_row, defect_rows, repair_rows) as dicts."""
    if not isinstance(doc, dict):
        raise ParseError("Message is not a JSON object")
    data = doc.get("data")
    if not isinstance(data, dict):
        raise ParseError("No 'data' object")
    insp_id = data.get("id")
    if not insp_id:
        raise ParseError("No data.id (inspection id)")
    insp_id = text(insp_id, 50)

    eq = obj(data, "forEquipment")
    loc = obj(data, "location")
    coords = obj(loc, "coordinates")
    inspector = obj(data, "inspector")
    driver = obj(data, "driver")
    checklist = obj(data, "inspectionChecklist")
    units = [u for u in arr(data, "organizationalUnits") if isinstance(u, dict)]

    odo, odo_uom = None, None
    for m in arr(eq, "metrics"):
        if isinstance(m, dict) and "odometer" in str(m.get("type", "")).lower():
            odo, odo_uom = number(m.get("reading")), text(m.get("uom"), 10)
            break

    start = utc_time(data.get("initialTimestamp"))
    end = utc_time(data.get("timestamp"))
    end_local = local_time(end)
    duration = int((end - start).total_seconds()) if (start and end) else None

    lat, lon = number(coords.get("lat")), number(coords.get("lon"))
    lat = round(lat, 6) if lat is not None and -90 <= lat <= 90 else None
    lon = round(lon, 6) if lon is not None and -180 <= lon <= 180 else None

    insp = {
        "InspectionID": insp_id,
        "EventID": text(doc.get("id") or insp_id, 50),
        "PSRawMessageID": raw_id,
        "EventTimeUTC": utc_time(doc.get("time")),
        "OrgID": text(data.get("orgId"), 50),
        "Package": text(data.get("package"), 100),
        "ChecklistID": text(checklist.get("id"), 50),
        "ChecklistName": text(data.get("checklistName") or checklist.get("name"), 200),
        "InspectionMoment": text(data.get("inspectionMoment"), 20),
        "InspectionStartUTC": start,
        "InspectionEndUTC": end,
        "InspectionStartLocal": local_time(start),
        "InspectionEndLocal": end_local,
        "InspectionDate": (end_local or end).date() if (end_local or end) else None,
        "DurationSeconds": duration,
        "IsSafe": flag(data.get("isSafe")),
        "RepairStatus": text(data.get("repairStatus"), 30),
        "NumberOfDefects": number(data.get("numberOfDefects"), True),
        "NumberOfMajorDefects": number(data.get("numberOfMajorDefects"), True),
        "NumberOfMinorDefects": number(data.get("numberOfMinorDefects"), True),
        "NumberOfUnspecifiedDefects": number(data.get("numberOfUnspecifiedDefects"), True),
        "EquipmentID": text(eq.get("equipmentId") or doc.get("subject"), 50),
        "EquipmentType": text(eq.get("equipmentType"), 20),
        "Jurisdiction": text(eq.get("jurisdiction"), 100),
        "LicensePlate": text(eq.get("licensePlate"), 30),
        "VIN": text(eq.get("vin"), 30),
        "OdometerReading": odo,
        "OdometerUOM": odo_uom,
        "IsInOrganization": flag(data.get("isInOrganization")),
        "PreviousAsset": text(data.get("previousAsset"), 50),
        "InspectorID": text(inspector.get("id"), 50),
        "InspectorUsername": text(inspector.get("username"), 100),
        "InspectorFirstName": text(inspector.get("firstName"), 100),
        "InspectorLastName": text(inspector.get("lastName"), 100),
        "InspectorType": text(inspector.get("type"), 30),
        "DriverID": text(driver.get("id"), 50),
        "DriverUsername": text(driver.get("username"), 100),
        "DriverFirstName": text(driver.get("firstName"), 100),
        "DriverLastName": text(driver.get("lastName"), 100),
        "Latitude": lat,
        "Longitude": lon,
        "City": place(loc.get("city"), 100),
        "StateOrProvince": text(loc.get("stateOrProvince"), 100),
        "OrgUnitID": text(units[0].get("id"), 50) if units else None,
        "OrgUnitName": text(units[0].get("name"), 200) if units else None,
        "OrgUnitCount": len(units),
        "AnnotationCount": len(arr(data, "annotations")),
        "AssetChangeCount": len(arr(data, "assetHistory")),
        "DvirProvider": text(data.get("dvirProvider"), 100),
        "ProviderInstance": text(data.get("providerInstance"), 100),
    }

    defects, repairs, seen = [], [], set()
    for comp in arr(data, "reportedComponents"):
        if not isinstance(comp, dict):
            continue
        for d in arr(comp, "foundDefects"):
            if not isinstance(d, dict) or not d.get("id"):
                continue
            did = text(d.get("id"), 50)
            if did in seen:              # same defect listed twice in one message
                continue
            seen.add(did)
            ack = obj(d, "acknowledgement")
            medias = [m for m in arr(d, "medias") if isinstance(m, dict)]
            history = [h for h in arr(d, "repairHistory") if isinstance(h, dict)]
            found = utc_time(d.get("foundAt"))
            defects.append({
                "InspectionID": insp_id,
                "DefectID": did,
                # where the defect was first reported (an open defect can be listed
                # again on later inspections); none given -> this inspection
                "OriginalInspectionID": text(d.get("inspectionId"), 50) or insp_id,
                "ComponentID": text(d.get("componentId") or comp.get("id"), 50),
                "ComponentName": text(d.get("componentName") or comp.get("name"), 200),
                "Description": text(d.get("description"), 500),
                "Comment": text(d.get("comment"), 1000),
                "Status": text(d.get("status"), 30),
                "Active": flag(d.get("active")),
                "IsMajor": flag(d.get("isMajor")),
                "FoundAtUTC": found,
                "FoundAtLocal": local_time(found),
                "AckUserName": text(ack.get("userName"), 100),
                "AckFirstName": text(ack.get("firstName"), 100),
                "AckLastName": text(ack.get("lastName"), 100),
                "AckIsRepaired": flag(ack.get("isRepaired")),
                "AckTimestampUTC": utc_time(ack.get("timestamp")),
                "MediaCount": len(medias),
                "FirstMediaURL": text(medias[0].get("full"), 1000) if medias else None,
                "RepairHistoryCount": len(history),
            })
            for i, h in enumerate(history, start=1):
                upd = utc_time(h.get("updatedAt"))
                repairs.append({
                    "InspectionID": insp_id,
                    "DefectID": did,
                    "Seq": i,
                    "RepairType": text(h.get("repairType"), 30),
                    "Status": text(h.get("status"), 30),
                    "Comment": text(h.get("comment"), 1000),
                    "UpdatedAtUTC": upd,
                    "UpdatedAtLocal": local_time(upd),
                    "UpdatedBy": text(h.get("updatedBy"), 100),
                    "UserName": text(h.get("userName"), 100),
                    "UserRole": text(h.get("userRole"), 30),
                    "IsThirdPartyUpdate": flag(h.get("isThirdPartyUpdate")),
                    "RepairOrder": text(h.get("repairOrder"), 50),
                })
    return insp, defects, repairs


# --------------------------------------------------------------------------
# Inspection Repair (repair.update) -> rows
# --------------------------------------------------------------------------
REPAIR_EVENT_COLUMNS = [
    "EventID", "Seq", "PSRawMessageID", "EventTimeUTC", "OrgID", "InspectionID", "EquipmentID",
    "ComponentID", "ComponentName", "DefectID", "DefectName", "DefectStatus", "IsMajor", "DriverComment",
    "RepairComment", "RepairStatus", "RepairOrder", "RepairUpdatedAtUTC", "RepairUpdatedAtLocal",
    "RepairUpdatedBy", "UserName", "UserRole", "IsThirdPartyUpdate", "DvirProvider",
]


def parse_repair_event(doc, raw_id):
    """Returns a list of PSInspectionRepairEvent rows (one per foundDefectRepairs entry)."""
    if not isinstance(doc, dict):
        raise ParseError("Message is not a JSON object")
    data = doc.get("data")
    if not isinstance(data, dict):
        raise ParseError("No 'data' object")
    event_id = doc.get("id")
    insp_id = data.get("inspectionId")
    if not event_id:
        raise ParseError("No event id")
    if not insp_id:
        raise ParseError("No data.inspectionId")
    items = [x for x in arr(data, "foundDefectRepairs") if isinstance(x, dict)]
    if not items:
        raise ParseError("No foundDefectRepairs entries")
    event_time = utc_time(doc.get("time"))
    rows = []
    for i, x in enumerate(items, start=1):
        if not x.get("foundDefectId"):
            raise ParseError("foundDefectRepairs[%d] has no foundDefectId" % i)
        upd = utc_time(x.get("repairUpdatedAt"))
        rows.append({
            "EventID": text(event_id, 50),
            "Seq": i,
            "PSRawMessageID": raw_id,
            "EventTimeUTC": event_time,
            "OrgID": text(data.get("orgId"), 50),
            "InspectionID": text(insp_id, 50),
            "EquipmentID": text(data.get("equipmentId"), 50),
            "ComponentID": text(x.get("componentId"), 50),
            "ComponentName": text(x.get("componentName"), 200),
            "DefectID": text(x.get("foundDefectId"), 50),
            "DefectName": text(x.get("foundDefectName"), 500),
            "DefectStatus": text(x.get("foundDefectStatus"), 30),
            "IsMajor": flag(x.get("foundDefectIsMajor")),
            "DriverComment": text(x.get("foundDefectDriverComment"), 1000),
            "RepairComment": text(x.get("repairComment"), 1000),
            "RepairStatus": text(x.get("repairStatus"), 30),
            "RepairOrder": text(x.get("repairOrder"), 50),
            "RepairUpdatedAtUTC": upd,
            "RepairUpdatedAtLocal": local_time(upd),
            "RepairUpdatedBy": text(x.get("repairUpdatedBy"), 100),
            # the sample has these per entry; the spec has them on data
            "UserName": text(x.get("username") or x.get("userName") or data.get("username"), 100),
            "UserRole": text(x.get("userRole") or data.get("userRole"), 30),
            "IsThirdPartyUpdate": flag(x.get("isThirdPartyUpdate")),
            "DvirProvider": text(x.get("dvirProvider") or data.get("dvirProvider"), 100),
        })
    return rows


# --------------------------------------------------------------------------
# Duty status (queue int.1) and Login (queue int.7) events -> rows (2026-11-03)
# --------------------------------------------------------------------------
DUTY_COLUMNS = [
    "EventID", "EventType", "RecordKind", "Action", "PSRawMessageID", "EventTimeUTC", "ChangeID",
    "OriginalChangeID", "DriverID", "DriverUsername", "DriverFirstName", "DriverLastName", "LogDate",
    "Status", "PcYmType", "EffectiveAtUTC", "EffectiveAtLocal", "CreatedAtUTC", "UpdatedAtUTC",
    "Latitude", "Longitude", "LocationType", "City", "StateCode", "Direction", "MilesFromCity",
    "PowerUnit", "VIN", "OdometerMiles", "RecordStatus", "AnnotationCount",
]
ANNOTATION_COLUMNS = [
    "AnnotationID", "EventID", "PSRawMessageID", "ParentChangeID", "ParentEventType", "DriverUsername",
    "LogDate", "CreatedAtUTC", "CreatedAtLocal", "Text", "OriginatorUsername", "OriginatorFirstName",
    "OriginatorLastName", "OriginatorUserType",
]
LOGIN_COLUMNS = [
    "EventID", "EventType", "PSRawMessageID", "EventTimeUTC", "DriverID", "DriverUsername",
    "DriverFirstName", "DriverLastName", "LogDate", "EffectiveAtUTC", "EffectiveAtLocal", "ProcessedAtUTC",
    "CreatedAtUTC", "UpdatedAtUTC", "Latitude", "Longitude", "LocationType", "City", "StateCode",
    "PowerUnit", "VIN", "OdometerMiles", "RecordStatus",
]


def short_type(event_type):
    """'com.mobility.transportation.apiservices.dutystatus.add.v1' -> 'dutystatus.add'"""
    t = str(event_type or "")
    i = t.find("apiservices.")
    t = t[i + len("apiservices."):] if i >= 0 else t
    return re.sub(r"\.v\d+$", "", t)[:40]


def _event_data(doc):
    """The event's data object. Platform Science's PC/YM sample puts the fields
    at the top level instead of under 'data'; accept both."""
    if not isinstance(doc, dict):
        raise ParseError("Message is not a JSON object")
    data = doc.get("data")
    return data if isinstance(data, dict) else doc


def log_date(value):
    if value in (None, ""):
        return None
    m = re.match(r"^(\d{4})-(\d{2})-(\d{2})", str(value))
    if not m:
        raise ParseError("Bad logDate: %r" % (value,))
    return datetime(int(m.group(1)), int(m.group(2)), int(m.group(3))).date()


def _coord(value, limit):
    v = number(value)
    return round(v, 6) if v is not None and -limit <= v <= limit else None


def _location(data):
    loc = obj(data, "location")
    c = obj(loc, "coordinate") or obj(loc, "coordinates")
    miles = number(loc.get("milesFromCity"))
    return {
        "Latitude": _coord(c.get("latitude", c.get("lat")), 90),
        "Longitude": _coord(c.get("longitude", c.get("lon")), 180),
        "LocationType": text(loc.get("type"), 20),
        "City": place(loc.get("city"), 100),
        "StateCode": text(loc.get("state"), 10),
        "Direction": text(loc.get("direction"), 4),
        "MilesFromCity": round(miles, 1) if miles is not None and 0 <= miles < 100000 else None,
    }


def _vehicle(data):
    v = obj(data, "vehicle")
    odo = number(v.get("odometer"))
    return {
        "PowerUnit": text(v.get("cmvPowerUnitNumber"), 50) or None,
        "VIN": text(v.get("vin"), 30) or None,
        "OdometerMiles": round(odo, 1) if odo is not None and 0 <= odo < 100000000 else None,   # -1 = unknown
    }


def _driver(doc, data):
    return {
        "DriverID": text(data.get("driverId"), 50),
        "DriverUsername": text(data.get("driverUsername") or doc.get("subject"), 100),
        "DriverFirstName": text(data.get("driverFirstName"), 100),
        "DriverLastName": text(data.get("driverLastName"), 100),
        "LogDate": log_date(data.get("logDate")),
    }


def _annotation_row(a, doc, raw_id, parent_id, parent_type, driver):
    if not isinstance(a, dict) or not a.get("id"):
        return None
    created = utc_time(a.get("createdAt"))
    return {
        "AnnotationID": text(a.get("id"), 50),
        "EventID": text(doc.get("id"), 50),
        "PSRawMessageID": raw_id,
        "ParentChangeID": text(parent_id, 50),
        "ParentEventType": text(parent_type, 20),
        "DriverUsername": driver["DriverUsername"],
        "LogDate": driver["LogDate"],
        "CreatedAtUTC": created,
        "CreatedAtLocal": local_time(created),
        "Text": text(a.get("text"), 1000),
        "OriginatorUsername": text(a.get("originatorUsername"), 100),
        "OriginatorFirstName": text(a.get("originatorFirstName"), 100),
        "OriginatorLastName": text(a.get("originatorLastName"), 100),
        "OriginatorUserType": text(a.get("originatorUserType"), 20),
    }


# short type -> (RecordKind, Action, change id field, parent type for annotations)
DUTY_KINDS = {
    "dutystatus.add":      ("Status", "Add", "statusChangeId", "StatusChange"),
    "dutystatus.delete":   ("Status", "Delete", "statusChangeId", "StatusChange"),
    "pcymchange.add":      ("PcYm", "Add", "pcYmChangeId", "PcYmChange"),
    "pcymchange.delete":   ("PcYm", "Delete", "pcYmChangeId", "PcYmChange"),
    "intermediatelog.add": ("Intermediate", "Add", "intermediateLogId", "IntermediateLog"),
}


def parse_duty_status(doc, raw_id):
    """Duty status / PC-YM / intermediate log event -> (PSDutyStatus row, annotation rows)."""
    data = _event_data(doc)
    event_id = doc.get("id")
    if not event_id:
        raise ParseError("No event id")
    st = short_type(doc.get("type"))
    if st not in DUTY_KINDS:
        raise ParseError("Unknown duty status event type %r" % (doc.get("type"),))
    kind, action, id_field, parent_type = DUTY_KINDS[st]
    change_id = data.get(id_field)
    if not change_id:
        raise ParseError("No %s" % id_field)
    driver = _driver(doc, data)
    if not driver["DriverUsername"]:
        raise ParseError("No driverUsername")
    eff = utc_time(data.get("effectiveAt"))
    anns = [a for a in arr(data, "annotations") if isinstance(a, dict)]
    row = {
        "EventID": text(event_id, 50),
        "EventType": st,
        "RecordKind": kind,
        "Action": action,
        "PSRawMessageID": raw_id,
        "EventTimeUTC": utc_time(doc.get("time")),
        "ChangeID": text(change_id, 50),
        "OriginalChangeID": text(data.get("originalStatusChangeEventId"), 50),
        "Status": text(data.get("status"), 20),
        "PcYmType": text(data.get("pcYmType"), 30),
        "EffectiveAtUTC": eff,
        "EffectiveAtLocal": local_time(eff),
        "CreatedAtUTC": utc_time(data.get("createdAt")),
        "UpdatedAtUTC": utc_time(data.get("updatedAt")),
        "RecordStatus": text(data.get("eventRecordStatus"), 10),
        "AnnotationCount": len(anns),
    }
    row.update(driver)
    row.update(_location(data))
    row.update(_vehicle(data))
    ann_rows = [r for r in (_annotation_row(a, doc, raw_id, change_id, parent_type, driver) for a in anns) if r]
    return row, ann_rows


def parse_annotation(doc, raw_id):
    """annotation.add -> (None, [annotation row])"""
    data = _event_data(doc)
    if not doc.get("id"):
        raise ParseError("No event id")
    driver = _driver(doc, data)
    a = data.get("annotation")
    if not isinstance(a, dict):              # the spec names it 'annotations'
        a = data.get("annotations")
        if isinstance(a, list):
            a = a[0] if a else None
    if not isinstance(a, dict) or not a.get("id"):
        raise ParseError("No annotation.id")
    return None, [_annotation_row(a, doc, raw_id, data.get("parentEventId"), data.get("parentEventType"), driver)]


LOGIN_KINDS = {"logininitiated.add": "LoginInitiated", "login.add": "Login", "logout.add": "Logout"}


def parse_login(doc, raw_id):
    """Login initiated / Login / Logout -> PSLogin row."""
    data = _event_data(doc)
    event_id = doc.get("id")
    if not event_id:
        raise ParseError("No event id")
    st = short_type(doc.get("type"))
    if st not in LOGIN_KINDS:
        raise ParseError("Unknown login event type %r" % (doc.get("type"),))
    driver = _driver(doc, data)
    if not driver["DriverUsername"]:
        raise ParseError("No driverUsername")
    eff = utc_time(data.get("effectiveAt") or data.get("initiatedAt"))
    loc = _location(data)
    row = {
        "EventID": text(event_id, 50),
        "EventType": LOGIN_KINDS[st],
        "PSRawMessageID": raw_id,
        "EventTimeUTC": utc_time(doc.get("time")),
        "EffectiveAtUTC": eff,
        "EffectiveAtLocal": local_time(eff),
        "ProcessedAtUTC": utc_time(data.get("processedAt")),
        "CreatedAtUTC": utc_time(data.get("createdAt")),
        "UpdatedAtUTC": utc_time(data.get("updatedAt")),
        "Latitude": loc["Latitude"], "Longitude": loc["Longitude"], "LocationType": loc["LocationType"],
        "City": loc["City"], "StateCode": loc["StateCode"],
        "RecordStatus": text(data.get("eventRecordStatus"), 10),
    }
    row.update(driver)
    row.update(_vehicle(data))
    return row


# --------------------------------------------------------------------------
# Availability (queue int.8) and Violations (queue int.2) -> rows (2026-11-04)
# --------------------------------------------------------------------------
_SPAN = re.compile(r"^(-)?(?:(\d+)\.)?(\d+):(\d{2}):(\d{2})(?:\.(\d+))?$")


def span_seconds(value):
    """Platform Science time span '[-][d.]hh:mm:ss[.fffffff]' -> whole seconds
    ('1.12:00:00' -> 129600, '17:20:09.7362027' -> 62410). None if blank."""
    if value in (None, ""):
        return None
    m = _SPAN.match(str(value).strip())
    if not m:
        raise ParseError("Bad time span: %r" % (value,))
    neg, d, h, mi, sec, frac = m.groups()
    total = int(d or 0) * 86400 + int(h) * 3600 + int(mi) * 60 + int(sec) + float("0." + (frac or "0"))
    total = int(round(total))
    return -total if neg else total


RULESET_COLUMNS = [
    "DriverUsername", "RuleSetID", "RuleSetName", "IsActive", "EventTimeUTC", "OverallDrivingSec",
    "ProjectedDrivingSec", "WellServiceOffDutySec", "DailyDrivingSec", "DailyOnDutySec", "DailyOffDutySec",
    "ShiftDrivingSec", "ShiftOnDutySec", "ShiftElapsedSec", "ShiftBeforeBreakSec", "NextStopAtUTC",
    "ShiftResetAtUTC", "CycleOnDutySec", "CycleOffDutyPeriodsSec", "CycleOnDutyBetweenOffSec",
    "CycleTimeGainedSec", "CycleResetMinimumSec", "CycleLastResetAtUTC", "CycleNextResetAtUTC",
]
AVAILABILITY_COLUMNS = [
    "DriverUsername", "DriverID", "DriverFirstName", "DriverLastName", "EventID", "PSRawMessageID",
    "EventTimeUTC", "CalculatedAtUTC", "CalculatedAtLocal", "LastStatus", "LastStatusAtUTC",
    "LastStatusAtLocal", "VehicleID", "RuleSetID", "RuleSetName", "RuleSetCount", "OverallDrivingSec",
    "ProjectedDrivingSec", "WellServiceOffDutySec", "DailyDrivingSec", "DailyOnDutySec", "DailyOffDutySec",
    "ShiftDrivingSec", "ShiftOnDutySec", "ShiftElapsedSec", "ShiftBeforeBreakSec", "NextStopAtUTC",
    "NextStopAtLocal", "ShiftResetAtUTC", "ShiftResetAtLocal", "CycleOnDutySec", "CycleOffDutyPeriodsSec",
    "CycleOnDutyBetweenOffSec", "CycleTimeGainedSec", "CycleResetMinimumSec", "CycleLastResetAtUTC",
    "CycleLastResetAtLocal", "CycleNextResetAtUTC", "CycleNextResetAtLocal",
]
DAILY_COLUMNS = ["DriverUsername", "LogDate", "DrivingSec", "OnDutySec", "OffDutySec", "SleeperBerthSec",
                 "StartOfDay", "EventTimeUTC"]


def _ruleset_row(r, username, event_time):
    daily = obj(r, "dailyRemainingTime")
    shift = obj(r, "workShiftRemainingTime")
    cycle = obj(r, "cycleRemainingTime")
    rid = number(r.get("ruleSetId"), True)
    if rid is None:
        return None
    return {
        "DriverUsername": username,
        "RuleSetID": rid,
        "RuleSetName": text(r.get("ruleSetName"), 100),
        "IsActive": flag(r.get("isRuleSetActive")),
        "EventTimeUTC": event_time,
        "OverallDrivingSec": span_seconds(r.get("overallDrivingTime")),
        "ProjectedDrivingSec": span_seconds(r.get("projectedDrivingTime")),
        "WellServiceOffDutySec": span_seconds(r.get("wellServiceOffDuty")),
        "DailyDrivingSec": span_seconds(daily.get("driving")),
        "DailyOnDutySec": span_seconds(daily.get("onDuty")),
        "DailyOffDutySec": span_seconds(daily.get("offDuty")),
        "ShiftDrivingSec": span_seconds(shift.get("driving")),
        "ShiftOnDutySec": span_seconds(shift.get("onDuty")),
        "ShiftElapsedSec": span_seconds(shift.get("elapsed")),
        "ShiftBeforeBreakSec": span_seconds(shift.get("onDutyBeforeRestBreak")),
        "NextStopAtUTC": utc_time(shift.get("nextStopAt")),
        "ShiftResetAtUTC": utc_time(shift.get("workShiftResetAt")),
        "CycleOnDutySec": span_seconds(cycle.get("onDuty")),
        "CycleOffDutyPeriodsSec": span_seconds(cycle.get("dutyOffDutyPeriods")),
        "CycleOnDutyBetweenOffSec": span_seconds(cycle.get("onDutyBetweenOffDuty")),
        "CycleTimeGainedSec": span_seconds(cycle.get("timeGained")),
        "CycleResetMinimumSec": span_seconds(cycle.get("offDutyResetMinimumTime")),
        "CycleLastResetAtUTC": utc_time(cycle.get("lastResetAt")),
        "CycleNextResetAtUTC": utc_time(cycle.get("nextResetAt")),
    }


def parse_availability(doc, raw_id):
    """-> (PSDriverAvailability row, ruleset rows, daily rows)"""
    data = _event_data(doc)
    if not doc.get("id"):
        raise ParseError("No event id")
    username = text(data.get("driverUsername") or doc.get("subject"), 100)
    if not username:
        raise ParseError("No driverUsername")
    event_time = utc_time(doc.get("time"))
    calc = utc_time(data.get("lastCalculatedAt"))
    last_at = utc_time(data.get("lastStatusEffectiveAt"))
    rulesets = [r for r in (_ruleset_row(x, username, event_time)
                            for x in arr(data, "availabilitiesByRuleSet") if isinstance(x, dict)) if r]
    # the active ruleset (several can be listed); none flagged -> the first
    active = next((r for r in rulesets if r["IsActive"] == 1), rulesets[0] if rulesets else None)
    main = {
        "DriverUsername": username,
        "DriverID": text(data.get("driverId"), 50),
        "DriverFirstName": text(data.get("driverFirstName"), 100),
        "DriverLastName": text(data.get("driverLastName"), 100),
        "EventID": text(doc.get("id"), 50),
        "PSRawMessageID": raw_id,
        "EventTimeUTC": event_time,
        "CalculatedAtUTC": calc,
        "CalculatedAtLocal": local_time(calc),
        "LastStatus": text(data.get("lastStatus"), 20),
        "LastStatusAtUTC": last_at,
        "LastStatusAtLocal": local_time(last_at),
        "VehicleID": text(data.get("vehicleId"), 50) or None,
        "RuleSetCount": len(rulesets),
    }
    copy = ["RuleSetID", "RuleSetName", "OverallDrivingSec", "ProjectedDrivingSec", "WellServiceOffDutySec",
            "DailyDrivingSec", "DailyOnDutySec", "DailyOffDutySec", "ShiftDrivingSec", "ShiftOnDutySec",
            "ShiftElapsedSec", "ShiftBeforeBreakSec", "NextStopAtUTC", "ShiftResetAtUTC", "CycleOnDutySec",
            "CycleOffDutyPeriodsSec", "CycleOnDutyBetweenOffSec", "CycleTimeGainedSec", "CycleResetMinimumSec",
            "CycleLastResetAtUTC", "CycleNextResetAtUTC"]
    for c in copy:
        main[c] = active[c] if active else None
    for c in ("NextStopAt", "ShiftResetAt", "CycleLastResetAt", "CycleNextResetAt"):
        main[c + "Local"] = local_time(main[c + "UTC"])
    days = []
    for d in arr(data, "dailyAccumulatedTime"):
        if not isinstance(d, dict) or not d.get("logDate"):
            continue
        days.append({
            "DriverUsername": username,
            "LogDate": log_date(d.get("logDate")),
            "DrivingSec": span_seconds(d.get("driving")),
            "OnDutySec": span_seconds(d.get("onDuty")),
            "OffDutySec": span_seconds(d.get("offDuty")),
            "SleeperBerthSec": span_seconds(d.get("sleeperBerth")),
            "StartOfDay": text(d.get("startOfDay"), 12),
            "EventTimeUTC": event_time,
        })
    return main, rulesets, days


VIOLATION_KINDS = {
    "violations.add":              (False, "Add"),
    "violations.delete":           (False, "Delete"),
    "violations.probable.add":     (True, "Add"),
    "violations.probable.update":  (True, "Update"),
    "violations.probable.delete":  (True, "Delete"),
}
VIOLATION_EVENT_COLUMNS = [
    "EventID", "EventType", "PSRawMessageID", "EventTimeUTC", "ViolationID", "IsProbable", "Action",
    "ViolationType", "StartUTC", "EndUTC", "DrivingTimeSec", "RangeCount", "DriverUsername",
]
VIOLATION_COLUMNS = [
    "ViolationID", "IsProbable", "Deleted", "ViolationType", "StartUTC", "StartLocal", "EndUTC", "EndLocal",
    "DrivingTimeSec", "RangeCount", "DriverID", "DriverUsername", "DriverFirstName", "DriverLastName",
    "FirstEventTimeUTC", "LastEventID", "LastEventType", "LastEventTimeUTC",
]
VIOLATION_RANGE_COLUMNS = ["ViolationID", "IsProbable", "Seq", "StartUTC", "StartLocal", "EndUTC", "EndLocal",
                           "DurationSec"]


def parse_violation(doc, raw_id):
    """-> (event row, current-state row, range rows)"""
    data = _event_data(doc)
    if not doc.get("id"):
        raise ParseError("No event id")
    st = short_type(doc.get("type"))
    if st not in VIOLATION_KINDS:
        raise ParseError("Unknown violation event type %r" % (doc.get("type"),))
    probable, action = VIOLATION_KINDS[st]
    vid = data.get("id")
    if not vid:
        raise ParseError("No data.id (violation id)")
    vid = text(vid, 50)
    event_time = utc_time(doc.get("time"))
    start, end = utc_time(data.get("violationStart")), utc_time(data.get("violationEnd"))
    ranges = []
    for i, r in enumerate([x for x in arr(data, "ranges") if isinstance(x, dict)], start=1):
        rs, re_ = utc_time(r.get("start")), utc_time(r.get("end"))
        ranges.append({"ViolationID": vid, "IsProbable": 1 if probable else 0, "Seq": i,
                       "StartUTC": rs, "StartLocal": local_time(rs), "EndUTC": re_, "EndLocal": local_time(re_),
                       "DurationSec": span_seconds(r.get("duration"))})
    username = text(data.get("driverUsername") or doc.get("subject"), 100)
    event = {
        "EventID": text(doc.get("id"), 50), "EventType": st, "PSRawMessageID": raw_id,
        "EventTimeUTC": event_time, "ViolationID": vid, "IsProbable": 1 if probable else 0, "Action": action,
        "ViolationType": text(data.get("violationType"), 40), "StartUTC": start, "EndUTC": end,
        "DrivingTimeSec": span_seconds(data.get("drivingTime")), "RangeCount": len(ranges),
        "DriverUsername": username,
    }
    current = {
        "ViolationID": vid, "IsProbable": 1 if probable else 0, "Deleted": 1 if action == "Delete" else 0,
        "ViolationType": event["ViolationType"], "StartUTC": start, "StartLocal": local_time(start),
        "EndUTC": end, "EndLocal": local_time(end), "DrivingTimeSec": event["DrivingTimeSec"],
        "RangeCount": len(ranges), "DriverID": text(data.get("driverId"), 50), "DriverUsername": username,
        "DriverFirstName": text(data.get("driverFirstName"), 100),
        "DriverLastName": text(data.get("driverLastName"), 100),
        "FirstEventTimeUTC": event_time, "LastEventID": event["EventID"], "LastEventType": st,
        "LastEventTimeUTC": event_time,
    }
    return event, current, ranges


# --------------------------------------------------------------------------
# One-minute breadcrumbs (queue int.17) -> dbo.PSVehiclePosition (2026-11-04)
# --------------------------------------------------------------------------
# Identical stationary points (2026-11-04): a truck standing still (0 mph) reports the
# same point every minute. A run of identical points is stored as its FIRST and LAST
# point only: the last one is moved forward to each new minute instead of adding a
# row, so arrival, departure, idle / parked duration and "latest ping" stay exact.
# Same = 0 mph and same ignition, driver(s), duty status, trailer and odometer, within
# SAME_POINT_METRES of the run's first point. POSITION_COLLAPSE_SAME=0 keeps every point.
COLLAPSE_SAME = os.environ.get("POSITION_COLLAPSE_SAME", "1") != "0"
SAME_POINT_METRES = 30
_RUNS = {}      # VehicleNumber -> {"sig", "first_utc", "lat", "lon", "tail_utc", "last_utc"}

POSITION_COLUMNS = [
    "VehicleNumber", "PositionUTC", "PositionLocal", "ReceivedUTC", "DeviceSerial", "VIN", "Latitude",
    "Longitude", "GPSSpeed", "ECMSpeed", "HeadingDegrees", "GPSOdometer", "ECMOdometer", "Ignition",
    "ECMFuelGallons", "TotalIdle", "DriverIDAlpha", "DutyStatus", "Driver2IDAlpha", "Driver2DutyStatus",
    "DriverCount", "TrailerNumber", "Trailer2Number", "TrailerCount",
]


def _whole(value, low, high):
    v = number(value)
    if v is None:
        return None
    v = int(round(v))
    return v if low <= v <= high else None


def parse_vehicle_position(doc, raw_id):
    """vehicleposition.update -> PSVehiclePosition row, or None when there is no
    position fix (left as Processed = 3, nothing stored)."""
    data = _event_data(doc)
    veh = obj(data, "vehicle")
    gps = obj(data, "gps")
    ecm = obj(data, "ecm")
    number_ = text(veh.get("vehicleNumber"), 20)
    if not number_:
        raise ParseError("No vehicle.vehicleNumber")
    pos = utc_time(data.get("positionTimestamp"))
    if pos is None:
        raise ParseError("No positionTimestamp")
    lat = number(gps.get("latitude"))
    lon = number(gps.get("longitude"))
    if lat is None or lon is None or not (-90 <= lat <= 90) or not (-180 <= lon <= 180) or (lat == 0 and lon == 0):
        return None
    pos = pos.replace(microsecond=0)
    drivers = [d for d in arr(data, "drivers") if isinstance(d, dict) and d.get("username")]
    trailers = [t for t in arr(data, "trailers") if isinstance(t, dict) and t.get("trailerNumber")]
    ign = data.get("ignition")
    rec = utc_time(data.get("receivedAt"))
    return {
        "VehicleNumber": number_.strip(),
        "PositionUTC": pos,
        "PositionLocal": local_time(pos) or pos,
        "ReceivedUTC": rec.replace(microsecond=0) if rec else None,
        "DeviceSerial": text(data.get("deviceSerialNumber") or doc.get("subject"), 30) or "",
        "VIN": text(veh.get("vin"), 30) or None,
        "Latitude": round(lat, 7),
        "Longitude": round(lon, 7),
        "GPSSpeed": _whole(gps.get("speed"), 0, 32767),
        "ECMSpeed": _whole(ecm.get("speed"), 0, 32767),
        "HeadingDegrees": _whole(gps.get("heading"), -32768, 32767),
        "GPSOdometer": _whole(gps.get("odometer"), 0, 2147483647),
        "ECMOdometer": _whole(ecm.get("odometer"), 0, 2147483647),
        "Ignition": None if ign is None else flag(ign),
        "ECMFuelGallons": _whole(ecm.get("fuel"), 0, 2147483647),
        "TotalIdle": _whole(data.get("totalIdle"), 0, 9223372036854775807),
        "DriverIDAlpha": text(drivers[0]["username"], 20).upper() if drivers else None,
        "DutyStatus": text(drivers[0].get("dutyStatus"), 20) if drivers else None,
        "Driver2IDAlpha": text(drivers[1]["username"], 20).upper() if len(drivers) > 1 else None,
        "Driver2DutyStatus": text(drivers[1].get("dutyStatus"), 20) if len(drivers) > 1 else None,
        "DriverCount": min(len(drivers), 255),
        "TrailerNumber": text(trailers[0]["trailerNumber"], 20) if trailers else None,
        "Trailer2Number": text(trailers[1]["trailerNumber"], 20) if len(trailers) > 1 else None,
        "TrailerCount": min(len(trailers), 255),
    }


def _metres(lat1, lon1, lat2, lon2):
    import math
    x = math.radians(lon2 - lon1) * math.cos(math.radians((lat1 + lat2) / 2.0))
    y = math.radians(lat2 - lat1)
    return math.sqrt(x * x + y * y) * 6371000.0


def _stationary(row):
    return (row["GPSSpeed"] or 0) == 0 and (row["ECMSpeed"] or 0) == 0


def _signature(row):
    """What must match for two stationary points to count as the same."""
    return (row["Ignition"], row["DriverIDAlpha"], row["DutyStatus"], row["Driver2IDAlpha"],
            row["TrailerNumber"], row["ECMOdometer"], row["GPSOdometer"])


def same_run(run, row):
    """True when row continues the identical stationary run."""
    if not COLLAPSE_SAME or run is None or not _stationary(row) or run["sig"] != _signature(row):
        return False
    return _metres(float(run["lat"]), float(run["lon"]), float(row["Latitude"]), float(row["Longitude"])) <= SAME_POINT_METRES



def insert_sql(table, columns):
    return "INSERT INTO dbo.%s (%s) VALUES (%s)" % (
        table, ", ".join(columns), ", ".join(["%s"] * len(columns)))


INS_INSPECTION = insert_sql("PSInspection", INSPECTION_COLUMNS + ["UpdateCount"])
INS_DEFECT = insert_sql("PSInspectionDefect", DEFECT_COLUMNS)
INS_REPAIR = insert_sql("PSInspectionRepair", REPAIR_COLUMNS)
INS_REPAIR_EVENT = insert_sql("PSInspectionRepairEvent", REPAIR_EVENT_COLUMNS)
INS_DUTY = insert_sql("PSDutyStatus", DUTY_COLUMNS)
INS_ANNOTATION = insert_sql("PSDutyAnnotation", ANNOTATION_COLUMNS)
INS_LOGIN = insert_sql("PSLogin", LOGIN_COLUMNS)
INS_AVAILABILITY = insert_sql("PSDriverAvailability", AVAILABILITY_COLUMNS)
INS_RULESET = insert_sql("PSDriverAvailabilityRuleSet", RULESET_COLUMNS)
INS_DAILY = insert_sql("PSDriverDailyTime", DAILY_COLUMNS)
INS_VIOLATION_EVENT = insert_sql("PSViolationEvent", VIOLATION_EVENT_COLUMNS)
INS_VIOLATION = insert_sql("PSViolation", VIOLATION_COLUMNS)
INS_VIOLATION_RANGE = insert_sql("PSViolationRange", VIOLATION_RANGE_COLUMNS)
INS_POSITION = insert_sql("PSVehiclePosition", POSITION_COLUMNS)


# --------------------------------------------------------------------------
# Writers: each returns ("parsed" | "updated" | "already", rows_detail)
# --------------------------------------------------------------------------
def _insert_inspection(cur, rows, update_count):
    insp, defects, repairs = rows
    cur.execute(INS_INSPECTION, tuple(insp[c] for c in INSPECTION_COLUMNS) + (update_count,))
    for d in defects:
        cur.execute(INS_DEFECT, tuple(d[c] for c in DEFECT_COLUMNS))
    for r in repairs:
        cur.execute(INS_REPAIR, tuple(r[c] for c in REPAIR_COLUMNS))


def write_inspection(cur, rows, is_update):
    """Create: insert if new, else 'already'.
    Update: a full copy of the inspection. Replaces the stored one (header,
    defects, repair history) when it is at least as new as what is stored;
    an older or out-of-order copy is ignored. An update for an inspection
    never seen is simply inserted."""
    insp, defects, _ = rows
    cur.execute("SELECT EventTimeUTC, UpdateCount FROM dbo.PSInspection WHERE InspectionID = %s",
                (insp["InspectionID"],))
    existing = cur.fetchone()
    if existing is None:
        _insert_inspection(cur, rows, 1 if is_update else 0)
        return "parsed", len(defects)
    if not is_update:
        return "already", 0
    stored_time, stored_count = existing[0], existing[1] or 0
    new_time = insp["EventTimeUTC"]
    if stored_time is not None and new_time is not None and new_time < stored_time:
        return "already", 0
    for t in ("PSInspectionRepair", "PSInspectionDefect", "PSInspection"):
        cur.execute("DELETE FROM dbo.%s WHERE InspectionID = %%s" % t, (insp["InspectionID"],))
    _insert_inspection(cur, rows, stored_count + 1)
    return "updated", len(defects)


def write_repair_event(cur, rows, is_update=False):
    cur.execute("SELECT COUNT(*) FROM dbo.PSInspectionRepairEvent WHERE EventID = %s", (rows[0]["EventID"],))
    if cur.fetchone()[0] > 0:
        return "already", 0
    for r in rows:
        cur.execute(INS_REPAIR_EVENT, tuple(r[c] for c in REPAIR_EVENT_COLUMNS))
    return "parsed", len(rows)


def _insert_annotations(cur, anns):
    n = 0
    for a in anns:
        cur.execute("SELECT COUNT(*) FROM dbo.PSDutyAnnotation WHERE AnnotationID = %s", (a["AnnotationID"],))
        if cur.fetchone()[0] == 0:
            cur.execute(INS_ANNOTATION, tuple(a[c] for c in ANNOTATION_COLUMNS))
            n += 1
    return n


def write_duty_status(cur, parsed, is_update=False):
    """Status / PC-YM / intermediate rows, plus their annotations. Annotation
    events have no status row. Returns 'already' when nothing was new."""
    row, anns = parsed
    added = 0
    if row is not None:
        cur.execute("SELECT COUNT(*) FROM dbo.PSDutyStatus WHERE EventID = %s AND EventType = %s",
                    (row["EventID"], row["EventType"]))
        if cur.fetchone()[0] == 0:
            cur.execute(INS_DUTY, tuple(row[c] for c in DUTY_COLUMNS))
            added += 1
    added += _insert_annotations(cur, anns)
    return ("parsed" if added else "already"), added


def write_login(cur, row, is_update=False):
    cur.execute("SELECT COUNT(*) FROM dbo.PSLogin WHERE EventID = %s AND EventType = %s",
                (row["EventID"], row["EventType"]))
    if cur.fetchone()[0] > 0:
        return "already", 0
    cur.execute(INS_LOGIN, tuple(row[c] for c in LOGIN_COLUMNS))
    return "parsed", 1


def write_availability(cur, parsed, is_update=False):
    """Keeps the CURRENT availability per driver: replaced when this event is at
    least as new as the stored one; an older (out-of-order) event is ignored.
    Daily totals: each log day keeps the newest totals."""
    main, rulesets, days = parsed
    newest = main["CalculatedAtUTC"] or main["EventTimeUTC"]
    cur.execute("SELECT COALESCE(CalculatedAtUTC, EventTimeUTC) FROM dbo.PSDriverAvailability "
                "WHERE DriverUsername = %s", (main["DriverUsername"],))
    row = cur.fetchone()
    changed = 0
    if row is None or row[0] is None or newest is None or newest >= row[0]:
        cur.execute("DELETE FROM dbo.PSDriverAvailability WHERE DriverUsername = %s", (main["DriverUsername"],))
        cur.execute(INS_AVAILABILITY, tuple(main[c] for c in AVAILABILITY_COLUMNS))
        cur.execute("DELETE FROM dbo.PSDriverAvailabilityRuleSet WHERE DriverUsername = %s", (main["DriverUsername"],))
        for r in rulesets:
            cur.execute(INS_RULESET, tuple(r[c] for c in RULESET_COLUMNS))
        changed += 1
    for d in days:
        cur.execute("SELECT EventTimeUTC FROM dbo.PSDriverDailyTime WHERE DriverUsername = %s AND LogDate = %s",
                    (d["DriverUsername"], d["LogDate"]))
        r = cur.fetchone()
        if r is None:
            cur.execute(INS_DAILY, tuple(d[c] for c in DAILY_COLUMNS))
            changed += 1
        elif r[0] is None or d["EventTimeUTC"] is None or d["EventTimeUTC"] >= r[0]:
            cur.execute("UPDATE dbo.PSDriverDailyTime SET DrivingSec = %s, OnDutySec = %s, OffDutySec = %s, "
                        "SleeperBerthSec = %s, StartOfDay = %s, EventTimeUTC = %s, UpdatedAt = SYSDATETIME() "
                        "WHERE DriverUsername = %s AND LogDate = %s",
                        (d["DrivingSec"], d["OnDutySec"], d["OffDutySec"], d["SleeperBerthSec"], d["StartOfDay"],
                         d["EventTimeUTC"], d["DriverUsername"], d["LogDate"]))
            changed += 1
    return ("parsed" if changed else "already"), changed


def write_violation(cur, parsed, is_update=False):
    """Every event goes to PSViolationEvent; PSViolation / PSViolationRange keep the
    violation's newest state (a delete sets Deleted = 1 and keeps the details)."""
    event, cur_row, ranges = parsed
    cur.execute("SELECT COUNT(*) FROM dbo.PSViolationEvent WHERE EventID = %s AND EventType = %s",
                (event["EventID"], event["EventType"]))
    if cur.fetchone()[0] > 0:
        return "already", 0
    cur.execute(INS_VIOLATION_EVENT, tuple(event[c] for c in VIOLATION_EVENT_COLUMNS))
    key = (cur_row["ViolationID"], cur_row["IsProbable"])
    cur.execute("SELECT LastEventTimeUTC FROM dbo.PSViolation WHERE ViolationID = %s AND IsProbable = %s", key)
    row = cur.fetchone()
    if row is None:
        cur.execute(INS_VIOLATION, tuple(cur_row[c] for c in VIOLATION_COLUMNS))
        for r in ranges:
            cur.execute(INS_VIOLATION_RANGE, tuple(r[c] for c in VIOLATION_RANGE_COLUMNS))
        return "parsed", 1
    t = cur_row["LastEventTimeUTC"]
    if row[0] is not None and t is not None and t < row[0]:
        return "parsed", 1                       # older than what we have: history only
    if cur_row["Deleted"]:
        cur.execute("UPDATE dbo.PSViolation SET Deleted = 1, LastEventID = %s, LastEventType = %s, "
                    "LastEventTimeUTC = %s, UpdatedAt = SYSDATETIME() WHERE ViolationID = %s AND IsProbable = %s",
                    (cur_row["LastEventID"], cur_row["LastEventType"], t) + key)
        return "parsed", 1
    cur.execute("UPDATE dbo.PSViolation SET Deleted = 0, ViolationType = COALESCE(%s, ViolationType), "
                "StartUTC = %s, StartLocal = %s, EndUTC = %s, EndLocal = %s, DrivingTimeSec = %s, RangeCount = %s, "
                "LastEventID = %s, LastEventType = %s, LastEventTimeUTC = %s, UpdatedAt = SYSDATETIME() "
                "WHERE ViolationID = %s AND IsProbable = %s",
                (cur_row["ViolationType"], cur_row["StartUTC"], cur_row["StartLocal"], cur_row["EndUTC"],
                 cur_row["EndLocal"], cur_row["DrivingTimeSec"], cur_row["RangeCount"], cur_row["LastEventID"],
                 cur_row["LastEventType"], t) + key)
    cur.execute("DELETE FROM dbo.PSViolationRange WHERE ViolationID = %s AND IsProbable = %s", key)
    for r in ranges:
        cur.execute(INS_VIOLATION_RANGE, tuple(r[c] for c in VIOLATION_RANGE_COLUMNS))
    return "parsed", 1


def _load_run(cur, v):
    """Rebuilds a truck's open run from its last two stored points (after a restart)."""
    cur.execute("SELECT TOP 2 PositionUTC, Latitude, Longitude, GPSSpeed, ECMSpeed, Ignition, DriverIDAlpha, "
                "DutyStatus, Driver2IDAlpha, TrailerNumber, ECMOdometer, GPSOdometer "
                "FROM dbo.PSVehiclePosition WHERE VehicleNumber = %s ORDER BY PositionUTC DESC", (v,))
    rows = []
    for r in cur.fetchall():
        rows.append({"PositionUTC": r[0], "Latitude": r[1], "Longitude": r[2], "GPSSpeed": r[3], "ECMSpeed": r[4],
                     "Ignition": None if r[5] is None else int(r[5]), "DriverIDAlpha": r[6], "DutyStatus": r[7],
                     "Driver2IDAlpha": r[8], "TrailerNumber": r[9],
                     "ECMOdometer": None if r[10] is None else int(r[10]),
                     "GPSOdometer": None if r[11] is None else int(r[11])})
    if not rows:
        return None
    last = rows[0]
    if not _stationary(last):
        return {"sig": None, "first_utc": None, "lat": 0, "lon": 0, "tail_utc": None, "last_utc": last["PositionUTC"]}
    run = {"sig": _signature(last), "first_utc": last["PositionUTC"], "lat": last["Latitude"],
           "lon": last["Longitude"], "tail_utc": None, "last_utc": last["PositionUTC"]}
    if len(rows) > 1 and same_run({"sig": _signature(rows[1]), "lat": rows[1]["Latitude"], "lon": rows[1]["Longitude"]}, last):
        run.update({"first_utc": rows[1]["PositionUTC"], "lat": rows[1]["Latitude"], "lon": rows[1]["Longitude"],
                    "tail_utc": last["PositionUTC"]})
    return run


def _new_run(row):
    if _stationary(row):
        return {"sig": _signature(row), "first_utc": row["PositionUTC"], "lat": row["Latitude"],
                "lon": row["Longitude"], "tail_utc": None, "last_utc": row["PositionUTC"]}
    return {"sig": None, "first_utc": None, "lat": 0, "lon": 0, "tail_utc": None, "last_utc": row["PositionUTC"]}


def write_vehicle_position(cur, row, is_update=False):
    """Stores the breadcrumb, collapsing identical stationary runs to first + last
    point, and keeps the per-day coverage that vGPSPosition uses.
    Returns ("parsed", rows added) or ("already", 0)."""
    if row is None:
        return "already", 0                         # no position fix
    v = row["VehicleNumber"]
    t_utc = row["PositionUTC"]
    cur.execute("SELECT COUNT(*) FROM dbo.PSVehiclePosition WHERE VehicleNumber = %s AND PositionUTC = %s "
                "AND DeviceSerial = %s", (v, t_utc, row["DeviceSerial"]))
    if cur.fetchone()[0] > 0:
        return "already", 0
    run = _RUNS.get(v)
    if run is None and v not in _RUNS:
        run = _load_run(cur, v)
    added = 0
    if run is not None and t_utc <= run["last_utc"]:
        # late / out of order: inside a collapsed identical run -> nothing new; else store it
        if run["tail_utc"] and run["first_utc"] <= t_utc <= run["tail_utc"] and same_run(run, row):
            return "already", 0
        cur.execute(INS_POSITION, tuple(row[c] for c in POSITION_COLUMNS))
        added = 1
    elif same_run(run, row) and run["tail_utc"] is not None:
        # continue the run: move its last point forward to this minute
        cur.execute("UPDATE dbo.PSVehiclePosition SET PositionUTC = %s, PositionLocal = %s, ReceivedUTC = %s, "
                    "Latitude = %s, Longitude = %s, HeadingDegrees = %s, ECMFuelGallons = %s, TotalIdle = %s "
                    "WHERE VehicleNumber = %s AND PositionUTC = %s",
                    (t_utc, row["PositionLocal"], row["ReceivedUTC"], row["Latitude"], row["Longitude"],
                     row["HeadingDegrees"], row["ECMFuelGallons"], row["TotalIdle"], v, run["tail_utc"]))
        if cur.rowcount == 0:                       # tail not found (deleted?) -> store as a new point
            cur.execute(INS_POSITION, tuple(row[c] for c in POSITION_COLUMNS))
            added = 1
        run["tail_utc"] = t_utc
        run["last_utc"] = t_utc
    elif same_run(run, row):
        # second identical point: stored, becomes the run's last point
        cur.execute(INS_POSITION, tuple(row[c] for c in POSITION_COLUMNS))
        added = 1
        run["tail_utc"] = t_utc
        run["last_utc"] = t_utc
    else:
        cur.execute(INS_POSITION, tuple(row[c] for c in POSITION_COLUMNS))
        added = 1
        run = _new_run(row)
    _RUNS[v] = run if run is not None else _new_run(row)

    t = row["PositionLocal"]
    day = t.date()
    cur.execute("UPDATE dbo.PSVehiclePositionDay SET "
                "FirstLocal = CASE WHEN %s < FirstLocal THEN %s ELSE FirstLocal END, "
                "LastLocal = CASE WHEN %s > LastLocal THEN %s ELSE LastLocal END, "
                "Received = Received + 1, Stored = Stored + %s "
                "WHERE VehicleNumber = %s AND PositionDate = %s",
                (t, t, t, t, added, v, day))
    if cur.rowcount == 0:
        cur.execute("INSERT INTO dbo.PSVehiclePositionDay (VehicleNumber, PositionDate, FirstLocal, LastLocal, "
                    "Received, Stored) VALUES (%s, %s, %s, %s, 1, %s)", (v, day, t, t, added))
    return "parsed", added


INSPECTION_UPDATE = "com.mobility.transportation.apiservices.instinctinspections.update.v1"
REPAIR_UPDATE = "com.mobility.transportation.apiservices.instinctinspections.repair.update.v1"

# event type -> (parse function, write function, is_update, counter name)
PARSERS = {
    INSPECTION_CREATE: (parse_inspection, write_inspection, False, "inspections"),
    INSPECTION_UPDATE: (parse_inspection, write_inspection, True, "inspections"),
    REPAIR_UPDATE: (parse_repair_event, write_repair_event, False, "repairs"),
}

# Duty status (int.1) and Login (int.7), 2026-11-03. Platform Science's login
# spec spells the header type "transporation"; both spellings are accepted.
for _prefix in ("com.mobility.transportation.apiservices.", "com.mobility.transporation.apiservices."):
    for _t in ("dutystatus.add", "dutystatus.delete", "pcymchange.add", "pcymchange.delete", "intermediatelog.add"):
        PARSERS[_prefix + _t + ".v1"] = (parse_duty_status, write_duty_status, False, "duty")
    PARSERS[_prefix + "annotation.add.v1"] = (parse_annotation, write_duty_status, False, "annotations")
    for _t in ("logininitiated.add", "login.add", "logout.add"):
        PARSERS[_prefix + _t + ".v1"] = (parse_login, write_login, False, "logins")

# Availability (int.8) and Violations (int.2), 2026-11-04
for _prefix in ("com.mobility.transportation.apiservices.", "com.mobility.transporation.apiservices."):
    PARSERS[_prefix + "availability.v1"] = (parse_availability, write_availability, False, "availability")
    for _t in VIOLATION_KINDS:
        PARSERS[_prefix + _t + ".v1"] = (parse_violation, write_violation, False, "violations")

# One-minute breadcrumbs (int.17), 2026-11-04
for _prefix in ("com.mobility.transportation.apiservices.", "com.mobility.transporation.apiservices."):
    PARSERS[_prefix + "vehicleposition.update.v1"] = (parse_vehicle_position, write_vehicle_position, False, "positions")

# counters that mean "a row was handled" (used to decide whether to keep going)
WORK_COUNTERS = ("inspections", "updated", "repairs", "duty", "annotations", "logins", "availability",
                 "violations", "positions", "already", "errors")


# --------------------------------------------------------------------------
# Batch processing against SQL
# --------------------------------------------------------------------------
def new_counts():
    return {"inspections": 0, "updated": 0, "repairs": 0, "duty": 0, "annotations": 0, "logins": 0,
            "availability": 0, "violations": 0, "positions": 0, "already": 0, "errors": 0, "defects": 0}


class Parser:
    """connect: function returning a new pymssql connection (autocommit off).
    log: function(message, level)."""

    def __init__(self, connect, log):
        self._connect = connect
        self._log = log
        self._conn = None

    def _connection(self):
        if self._conn is None:
            self._conn = self._connect()
        return self._conn

    def close(self):
        try:
            if self._conn is not None:
                self._conn.close()
        except Exception:
            pass
        self._conn = None

    def retry_errors(self):
        conn = self._connection()
        cur = conn.cursor()
        types = list(PARSERS)
        cur.execute("UPDATE dbo.PSRawMessage SET Processed = 0 WHERE Processed = 2 AND EventType IN (%s)"
                    % ", ".join(["%s"] * len(types)), tuple(types))
        n = cur.rowcount
        conn.commit()
        return n

    def run_batch(self, limit=BATCH_SIZE):
        """Parse up to `limit` waiting rows, oldest first. Returns counts.
        Raises if SQL is unavailable."""
        counts = new_counts()
        conn = self._connection()
        cur = conn.cursor()
        types = list(PARSERS)
        try:
            cur.execute("SELECT TOP %d PSRawMessageID, EventType, Payload FROM dbo.PSRawMessage "
                        "WHERE Processed = 0 AND EventType IN (%s) ORDER BY PSRawMessageID"
                        % (int(limit), ", ".join(["%s"] * len(types))), tuple(types))
            rows = cur.fetchall()
            conn.commit()
        except Exception:
            self.close()
            raise

        for raw_id, event_type, payload in rows:
            parse, write, is_update, counter = PARSERS[event_type]
            # 1. Turn the JSON into rows (no SQL yet)
            try:
                parsed = parse(json.loads(payload), raw_id)
            except (ParseError, ValueError, TypeError, KeyError, AttributeError) as e:
                self._mark(raw_id, 2)
                counts["errors"] += 1
                self._log("Parse error, PSRawMessageID %s (%s): %s"
                          % (raw_id, short_type(event_type), e), "WARNING")
                continue

            # 2. Write them in one transaction, together with the Processed flag
            try:
                cur = conn.cursor()
                result, n = write(cur, parsed, is_update)
                cur.execute("UPDATE dbo.PSRawMessage SET Processed = %s WHERE PSRawMessageID = %s",
                            (3 if result == "already" else 1, raw_id))
                conn.commit()
                if result == "already":
                    counts["already"] += 1
                elif result == "updated":
                    counts["updated"] += 1
                    counts["defects"] += n
                else:
                    counts[counter] += 1
                    if counter == "inspections":
                        counts["defects"] += n
            except Exception as e:
                try:
                    conn.rollback()
                except Exception:
                    pass
                # A bad value for this row (e.g. out of range) -> mark it and go on.
                # If even the mark fails, SQL is down -> stop the batch.
                if self._mark(raw_id, 2):
                    counts["errors"] += 1
                    self._log("Parse error, PSRawMessageID %s (SQL): %s" % (raw_id, e), "WARNING")
                else:
                    self.close()
                    raise

        # 3. TMT unit numbers for what was just loaded (2026-10-29, sql/07). A
        #    failure here never stops parsing: the rows stay unmatched and the
        #    next pass (or the nightly job) matches them.
        if counts["inspections"] or counts["updated"] or counts["repairs"]:
            self.match_units()
        # 4. Place names on new breadcrumbs (2026-11-04, sql/17). Same: a failure
        #    is warned once and the rows are picked up by the next pass / nightly.
        if counts["positions"]:
            self.fill_places()
        return counts

    def fill_places(self):
        """Runs dbo.usp_PSFillPositionPlace (Location on breadcrumbs inside a known place)."""
        try:
            conn = self._connection()
            cur = conn.cursor()
            cur.execute("EXEC dbo.usp_PSFillPositionPlace")
            conn.commit()
            self._place_warned = False
            return True
        except Exception as e:
            try:
                conn.rollback()
            except Exception:
                pass
            if not getattr(self, "_place_warned", False):
                self._log("Breadcrumb place names (usp_PSFillPositionPlace) failed, left for later: %s" % e, "WARNING")
                self._place_warned = True
            return False

    def match_units(self):
        """Runs dbo.usp_PSMatchUnits (fills TMTUnitNumber / UnitMatch). Returns True if it ran."""
        try:
            conn = self._connection()
            cur = conn.cursor()
            cur.execute("EXEC dbo.usp_PSMatchUnits")
            try:
                cur.fetchall()
            except Exception:
                pass
            conn.commit()
            self._match_warned = False
            return True
        except Exception as e:
            try:
                conn.rollback()
            except Exception:
                pass
            # Warn once (e.g. sql/07 not run yet), not on every pass
            if not getattr(self, "_match_warned", False):
                self._log("Unit matching (usp_PSMatchUnits) failed, rows left unmatched: %s" % e, "WARNING")
                self._match_warned = True
            return False

    def _mark(self, raw_id, value):
        try:
            conn = self._connection()
            cur = conn.cursor()
            cur.execute("UPDATE dbo.PSRawMessage SET Processed = %s WHERE PSRawMessageID = %s", (value, raw_id))
            conn.commit()
            return True
        except Exception:
            self.close()
            return False


# --------------------------------------------------------------------------
# Command line
# --------------------------------------------------------------------------
def _sql_connect():
    import pymssql
    return pymssql.connect(
        server=os.environ.get("SQL_SERVER", "CnySQL1"), port=int(os.environ.get("SQL_PORT", "1433")),
        user=os.environ["SQL_USER"], password=os.environ["SQL_PASSWORD"],
        database=os.environ.get("SQL_DATABASE", "DBA"), login_timeout=15, timeout=120,
        autocommit=False, appname="ps_parse")


def main(argv):
    if len(argv) >= 3 and argv[1] == "--test":
        with open(argv[2], encoding="utf-8") as f:
            doc = json.load(f)
        etype = doc.get("type")
        if etype not in PARSERS:
            print("No parser for event type %r (it would stay at Processed = 0)" % etype)
            return 1
        print("Event type: %s" % etype)
        if PARSERS[etype][0] in (parse_duty_status, parse_annotation):
            row, anns = PARSERS[etype][0](doc, 0)
            if row is not None:
                print("PSDutyStatus:")
                for c in DUTY_COLUMNS:
                    print("  %-20s %r" % (c, row[c]))
            for a in anns:
                print("PSDutyAnnotation:")
                for c in ANNOTATION_COLUMNS:
                    print("  %-20s %r" % (c, a[c]))
            return 0
        if PARSERS[etype][0] is parse_vehicle_position:
            row = parse_vehicle_position(doc, 0)
            print("PSVehiclePosition:" if row else "No position fix: nothing stored")
            for c in POSITION_COLUMNS if row else []:
                print("  %-18s %r" % (c, row[c]))
            return 0
        if PARSERS[etype][0] is parse_availability:
            main, rulesets, days = parse_availability(doc, 0)
            print("PSDriverAvailability:")
            for c in AVAILABILITY_COLUMNS:
                print("  %-26s %r" % (c, main[c]))
            for r in rulesets:
                print("PSDriverAvailabilityRuleSet: %s %s active=%s overall=%s shift=%s cycle=%s"
                      % (r["RuleSetID"], r["RuleSetName"], r["IsActive"], r["OverallDrivingSec"],
                         r["ShiftDrivingSec"], r["CycleOnDutySec"]))
            for d in days:
                print("PSDriverDailyTime: %s driving=%s onDuty=%s off=%s sleeper=%s"
                      % (d["LogDate"], d["DrivingSec"], d["OnDutySec"], d["OffDutySec"], d["SleeperBerthSec"]))
            return 0
        if PARSERS[etype][0] is parse_violation:
            event, current, ranges = parse_violation(doc, 0)
            print("PSViolation:")
            for c in VIOLATION_COLUMNS:
                print("  %-20s %r" % (c, current[c]))
            for r in ranges:
                print("PSViolationRange: %r" % (r,))
            return 0
        if PARSERS[etype][0] is parse_login:
            print("PSLogin:")
            row = parse_login(doc, 0)
            for c in LOGIN_COLUMNS:
                print("  %-20s %r" % (c, row[c]))
            return 0
        if PARSERS[etype][0] is parse_repair_event:
            for r in parse_repair_event(doc, 0):
                print("PSInspectionRepairEvent #%s:" % r["Seq"])
                for c in REPAIR_EVENT_COLUMNS:
                    print("  %-22s %r" % (c, r[c]))
            return 0
        insp, defects, repairs = parse_inspection(doc, 0)
        print("PSInspection%s:" % (" (replaces the stored copy if newer)" if PARSERS[etype][2] else ""))
        for c in INSPECTION_COLUMNS:
            print("  %-28s %r" % (c, insp[c]))
        for d in defects:
            print("PSInspectionDefect: %s | %s | %s | major=%s status=%s found=%s repairs=%s"
                  % (d["DefectID"], d["ComponentName"], d["Description"], d["IsMajor"], d["Status"],
                     d["FoundAtLocal"], d["RepairHistoryCount"]))
        for r in repairs:
            print("PSInspectionRepair: %s #%s %s %s %s by %s (%s)"
                  % (r["DefectID"][:8], r["Seq"], r["RepairType"], r["Status"], r["UpdatedAtLocal"],
                     r["UserName"], r["UserRole"]))
        return 0

    def log(msg, level="INFO"):
        print("%s %s" % (level, msg))

    p = Parser(_sql_connect, log)
    try:
        if "--retry-errors" in argv:
            print("Rows put back for retry: %d" % p.retry_errors())
        total = new_counts()
        while True:
            c = p.run_batch()
            for k in total:
                total[k] += c[k]
            if sum(c[k] for k in WORK_COUNTERS) == 0:
                break
        print("Inspections: %(inspections)d new, %(updated)d updated (%(defects)d defect rows). "
              "Repair events: %(repairs)d. Duty status: %(duty)d. Annotations: %(annotations)d. "
              "Logins: %(logins)d. Availability: %(availability)d. Violations: %(violations)d. "
              "Breadcrumbs: %(positions)d. "
              "Already loaded: %(already)d. Errors: %(errors)d." % total)
    finally:
        p.close()
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
