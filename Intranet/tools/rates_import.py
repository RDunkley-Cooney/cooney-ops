#!/usr/bin/env python3
"""
Customer Rates: turn the rates workbook (one sheet per customer, in the five layouts A-E) into one SQL Server script that loads dbo.RateCustomer, RateContact, RateSchedule,
RateItem, RatePrice and RateTerm (sql/255_Create-CustomerRates.sql must have been run). Meant to be run ONCE for the full workbook: the script refuses to run if RateCustomer already has rows.

    python3 rates_import.py "Rates for All.xlsx" > 256_Import-CustomerRates.sql       (the summary of what was found goes to the screen / stderr)
    add --redact to leave customer names out of that summary (sheet numbers only), e.g. when you want to show someone the summary without the names.
It runs entirely on your own computer or server (needs python3 and `pip install openpyxl`): nothing is uploaded anywhere.

Layouts, recognised from the sheet itself (not the sheet name):
  A  Origin / Destination / Rate / Effective Date / Notes rows              -> one LANE table, one rate column (named for the year), each lane keeps its own Effective date
  B  contact + "Accessorial Charges Agreement" only                          -> no rate table
  C  3rd party carrier: "STC TO TORONTO" rows with a rate per effective date  -> one LANE table (what we pay)
  D  Mileage Tariff (bands x years) AND Point to Point Rates (from/to x years) -> a MILEAGE table and a LANE table
  E  Mileage Tariff only                                                      -> one MILEAGE table
Every layout: name (A1), TMW account code (A2), Contact / Email / Phone (rows 4-6, more than one contact when the labels repeat), and the numbered terms under
"Accessorial Charges Agreement" with its "Effective: <date> to <date>" line (becomes the agreement dates). The yearly load statistics blocks are not imported (the page works them out from the Orders data).
"""
import sys, re, datetime
import openpyxl

def clean(v):
    if v is None: return None
    if isinstance(v, str):
        v = v.replace('\xa0', ' ').strip()
        return v or None
    return v

def sq(v):
    if v is None: return 'NULL'
    return "N'" + str(v).replace("'", "''") + "'"
def sd(v):
    return "'" + v.strftime('%Y-%m-%d') + "'" if v else 'NULL'
def num(v):
    if v is None or isinstance(v, bool): return None
    if isinstance(v, (int, float)): return v
    try: return float(str(v).replace(',', '').replace('$', ''))
    except Exception: return None
def fmt(n): return repr(round(float(n), 4)).rstrip('0').rstrip('.') if n is not None else 'NULL'

def parse_date(t):
    t = re.sub(r'[.:]+$', '', t.strip())
    for f in ('%b %d, %Y', '%B %d, %Y', '%b %d %Y', '%B %d %Y', '%Y-%m-%d'):
        try: return datetime.datetime.strptime(t, f).date()
        except ValueError: pass
    return None

def parse_effective(t):
    m = re.match(r'(?i)^\s*effective\s*:?\s*(.+?)(?:\s+to\s+(.+?))?\s*[.:]?\s*$', t)
    if not m: return None, None
    return parse_date(m.group(1)), (parse_date(m.group(2)) if m.group(2) else None)

def cell(ws, r, c): return clean(ws.cell(row=r, column=c).value)

def contacts_of(ws):
    out = []; cur = None
    for r in range(3, 14):
        a = cell(ws, r, 1); b = cell(ws, r, 2)
        if not isinstance(a, str): continue
        k = a.lower().rstrip(':').strip()
        if k == 'contact':
            cur = {'name': None, 'title': None, 'email': None, 'phone': None}; out.append(cur)
            if b:
                parts = [p.strip() for p in str(b).split(' / ', 1)]; cur['name'] = parts[0]; cur['title'] = parts[1] if len(parts) > 1 else None
        elif k == 'email' and b:
            if cur is None: cur = {'name': None, 'title': None, 'email': None, 'phone': None}; out.append(cur)
            cur['email'] = b
        elif k == 'phone' and b:
            if cur is None: cur = {'name': None, 'title': None, 'email': None, 'phone': None}; out.append(cur)
            cur['phone'] = str(b)
    return [c for c in out if c['name'] or c['email'] or c['phone']]

def find(ws, pred, c0=1, c1=None, r0=1):
    for r in range(r0, ws.max_row + 1):
        for c in range(c0, (c1 or ws.max_column) + 1):
            v = cell(ws, r, c)
            if pred(v): return r, c
    return None

def terms_of(ws):
    hit = find(ws, lambda v: isinstance(v, str) and v.lower().startswith('accessorial charges agreement'), 1, 1)
    eff = exp = None; terms = []
    if not hit: return eff, exp, terms
    r = hit[0] + 1
    while r <= ws.max_row:
        v = cell(ws, r, 1)
        if isinstance(v, str):
            if v.lower().startswith('effective'): eff, exp = parse_effective(v)
            else: terms.append(re.sub(r'^\s*\d+\s*[.)]\s*', '', v).strip())
        r += 1
    return eff, exp, terms

def sheet_to_customer(ws):
    name = cell(ws, 1, 1); tmw = cell(ws, 2, 1)
    cu = {'sheet': ws.title, 'name': name, 'tmw': (str(tmw) if tmw else None), 'contacts': contacts_of(ws), 'schedules': [], 'warn': []}
    cu['eff'], cu['exp'], cu['terms'] = terms_of(ws)
    mileage = find(ws, lambda v: isinstance(v, str) and v.lower().startswith('mileage tariff'), 1, 1)
    p2p = find(ws, lambda v: isinstance(v, str) and v.lower().startswith('point to point'))
    hdrA = find(ws, lambda v: v == 'Origin', 1, 1)
    carrier = None
    for r in range(1, min(ws.max_row, 20) + 1):
        if cell(ws, r, 1) is None and isinstance(cell(ws, r, 2), datetime.datetime): carrier = r; break
    def grid(r0, c_from, c_to, c_per0, c_per1, kind, per_from_header=True):
        """rows below header row r0 until column c_from is empty"""
        pers = [(c, cell(ws, r0, c)) for c in range(c_per0, c_per1 + 1) if cell(ws, r0, c) is not None]
        items = []; r = r0 + 1
        while r <= ws.max_row and cell(ws, r, c_from) is not None:
            prices = []
            for c, p in pers:
                n = num(cell(ws, r, c))
                if n is not None: prices.append((p, n))
            if kind == 'MILEAGE':
                items.append({'mf': int(num(cell(ws, r, c_from)) or 0), 'mt': int(num(cell(ws, r, c_to)) or 0), 'prices': prices})
            else:
                items.append({'o': str(cell(ws, r, c_from)), 'd': str(cell(ws, r, c_to) or ''), 'prices': prices})
            r += 1
        return [str(p[1]) if not isinstance(p[1], datetime.datetime) else p[1].strftime('%Y-%m-%d') for p in pers], items
    if carrier:   # C
        cu['type'] = 'C'; pers = [(c, cell(ws, carrier, c)) for c in range(2, ws.max_column + 1) if isinstance(cell(ws, carrier, c), datetime.datetime)]
        items = []; r = carrier + 1
        while r <= ws.max_row:
            a = cell(ws, r, 1)
            if isinstance(a, str) and a.lower().startswith('accessorial'): break
            if isinstance(a, str):
                prices = [(p.strftime('%Y-%m-%d'), num(cell(ws, r, c)), p.date()) for c, p in pers if num(cell(ws, r, c)) is not None]
                if prices:
                    m = re.split(r'(?i)\s+to\s+', a, maxsplit=1); o, d = (m[0], m[1]) if len(m) > 1 else (a, '')
                    items.append({'o': o.strip(), 'd': d.strip(), 'prices': [(p, n, e) for p, n, e in prices]})
            r += 1
        cu['schedules'].append({'kind': 'LANE', 'title': 'Carrier rates (what we pay)', 'unit': None, 'items': items})
    elif mileage and p2p:   # D
        cu['type'] = 'D'
        h = find(ws, lambda v: v == 'Origin', 1, 1); h2 = find(ws, lambda v: v == 'From', 1)
        title = ' - '.join([str(x).strip() for x in (cell(ws, mileage[0], 1), cell(ws, mileage[0] + 1, 1)) if x])
        pers, items = grid(h[0], 1, 2, 3, 6, 'MILEAGE'); cu['schedules'].append({'kind': 'MILEAGE', 'title': title or 'Mileage tariff', 'unit': None, 'items': items})
        t2 = ' - '.join([str(x).strip() for x in (cell(ws, p2p[0], p2p[1]), cell(ws, p2p[0] + 1, p2p[1])) if x])
        pers2, items2 = grid(h2[0], h2[1], h2[1] + 1, h2[1] + 2, h2[1] + 5, 'LANE'); cu['schedules'].append({'kind': 'LANE', 'title': t2 or 'Point to point rates', 'unit': None, 'items': items2})
    elif mileage:   # E
        cu['type'] = 'E'; h = hdrA
        if not h: cu['warn'].append('mileage tariff header row (Origin / Dest) not found')
        else:
            pers, items = grid(h[0], 1, 2, 3, 6, 'MILEAGE'); cu['schedules'].append({'kind': 'MILEAGE', 'title': (cell(ws, mileage[0], 1) or 'Mileage tariff').strip(), 'unit': None, 'items': items})
    elif hdrA and cell(ws, hdrA[0], 3) == 'Rate':   # A
        cu['type'] = 'A'; items = []; r = hdrA[0] + 1; years = []
        while r <= ws.max_row and (cell(ws, r, 1) or cell(ws, r, 2)):
            d = cell(ws, r, 4); n = num(cell(ws, r, 3))
            if isinstance(d, datetime.datetime): years.append(d.year)
            # each lane's own Effective Date is that lane's date (not a rate column); the rates all go in one column, named for the year, so years can be compared later
            items.append({'o': str(cell(ws, r, 1) or ''), 'd': str(cell(ws, r, 2) or ''), 'notes': cell(ws, r, 5), 'eff': d.date() if isinstance(d, datetime.datetime) else None, 'prices': [('@YEAR', n, None)] if n is not None else []})
            r += 1
        yr = str(max(years)) if years else 'Current'
        for it in items: it['prices'] = [(yr, p[1], p[2]) for p in it['prices']]
        cu['schedules'].append({'kind': 'LANE', 'title': 'Lane rates', 'unit': None, 'items': items})
    else:
        cu['type'] = 'B'
    return cu

def to_sql(customers, src):
    o = []; w = o.append
    w("-- Customer Rates: one-time load of %s (%d sheets). Generated by tools/rates_import.py. Run after sql/255_Create-CustomerRates.sql." % (src, len(customers)))
    w("USE [DBA];\nGO\nSET NOCOUNT ON; SET XACT_ABORT ON;\nBEGIN TRAN;\nIF EXISTS (SELECT 1 FROM dbo.RateCustomer)\nBEGIN\n    RAISERROR('dbo.RateCustomer already has rows: this load is a one-time import and was not run.', 16, 1);\n    ROLLBACK TRAN; RETURN;\nEND\nDECLARE @c int, @s int, @i int;")
    for cu in customers:
        w("\n-- ---- sheet %s: %s (type %s) ----" % (cu['sheet'], cu['name'], cu['type']))
        w("INSERT INTO dbo.RateCustomer (Name, TMWCode, RateType, EffectiveDate, ExpiryDate, CreatedBy, LastUpdatedBy) VALUES (%s, %s, '%s', %s, %s, N'Workbook import', N'Workbook import');\nSET @c = SCOPE_IDENTITY();"
          % (sq(cu['name']), sq(cu['tmw']), cu['type'], sd(cu['eff']), sd(cu['exp'])))
        for n, k in enumerate(cu['contacts']):
            w("INSERT INTO dbo.RateContact (CustomerID, Name, Title, Email, Phone, IsPrimary, SortOrder) VALUES (@c, %s, %s, %s, %s, %d, %d);" % (sq(k['name']), sq(k['title']), sq(k['email']), sq(k['phone']), 1 if n == 0 else 0, n + 1))
        for n, t in enumerate(cu['terms']):
            w("INSERT INTO dbo.RateTerm (CustomerID, SortOrder, TermText) VALUES (@c, %d, %s);" % (n + 1, sq(t)))
        for sn, s in enumerate(cu['schedules']):
            w("INSERT INTO dbo.RateSchedule (CustomerID, Kind, Title, RateUnit, SortOrder) VALUES (@c, '%s', %s, %s, %d);\nSET @s = SCOPE_IDENTITY();" % (s['kind'], sq(s['title']), sq(s['unit']), sn + 1))
            for ino, it in enumerate(s['items']):
                w("INSERT INTO dbo.RateItem (ScheduleID, Origin, Destination, MileFrom, MileTo, Notes, EffectiveDate, ExpiryDate, SortOrder) VALUES (@s, %s, %s, %s, %s, %s, %s, %s, %d);\nSET @i = SCOPE_IDENTITY();" % (
                    sq(it.get('o')), sq(it.get('d') or None), it['mf'] if 'mf' in it else 'NULL', it['mt'] if 'mt' in it else 'NULL', sq(it.get('notes')), sd(it.get('eff')), sd(it.get('exp')), ino + 1))
                rows = []
                for p in it['prices']:
                    per = p[0]; n = p[1]; eff = p[2] if len(p) > 2 else None
                    if not eff and re.match(r'^\d{4}-\d{2}-\d{2}$', str(per)): eff = datetime.datetime.strptime(per, '%Y-%m-%d').date()
                    rows.append("(@i, '%s', %s, %s)" % (str(per).replace("'", "''"), sd(eff), fmt(n)))
                if rows: w("INSERT INTO dbo.RatePrice (ItemID, Period, EffectiveDate, Rate) VALUES " + ", ".join(rows) + ";")
    w("\nCOMMIT TRAN;\nGO\nSELECT (SELECT COUNT(*) FROM dbo.RateCustomer) AS Customers, (SELECT COUNT(*) FROM dbo.RateContact) AS Contacts, (SELECT COUNT(*) FROM dbo.RateSchedule) AS RateTables, (SELECT COUNT(*) FROM dbo.RateItem) AS RateRows, (SELECT COUNT(*) FROM dbo.RatePrice) AS Prices, (SELECT COUNT(*) FROM dbo.RateTerm) AS Terms;")
    return "\n".join(o) + "\n"

def main():
    args = [a for a in sys.argv[1:] if a != '--redact']; redact = '--redact' in sys.argv
    if not args: sys.exit(__doc__)
    wb = openpyxl.load_workbook(args[0], data_only=True)
    cus = []
    for ws in wb:
        cu = sheet_to_customer(ws)
        if not cu['name']: print('skipped sheet %r: no name in A1' % ws.title, file=sys.stderr); continue
        cus.append(cu)
        print('%-12s %-30s type %s  contacts %d  terms %2d  tables %s  %s%s' % ('sheet %d' % len(cus) if redact else ws.title[:12], '(name hidden)' if redact else str(cu['name'])[:30], cu['type'], len(cu['contacts']), len(cu['terms']),
              ['%s:%d' % (s['kind'][0], len(s['items'])) for s in cu['schedules']], ('%s to %s' % (cu['eff'], cu['exp'])) if cu['eff'] else 'no dates', ('  WARN ' + '; '.join(cu['warn'])) if cu['warn'] else ''), file=sys.stderr)
    sys.stdout.write(to_sql(cus, args[0].split('/')[-1]))

if __name__ == '__main__': main()
