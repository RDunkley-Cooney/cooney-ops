CREATE VIEW VIEW_TRACEDETAILS
AS
SELECT traceid,
case property
when 1 then 'Trace Options'
when 2 then 'FileName'
when 3 then 'MaxSize'
when 4 then 'StopTime'
when 5 then 'Current Trace status'
end AS TYPE,
value FROM :: fn_trace_getinfo(default)
GO
