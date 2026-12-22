# Lists > Trailers: Last TMW move column (Dec 22, 2026)

The latest completed pickup or drop on a TMW order with that trailer, last 3 years (dbo.OrderStops, already readable by report_ro).

- **SQL / grants:** none.
- **Copy to lamp** (`/var/www/intranet`), in this order: `includes/tmw-last-move.php`, `includes/page-notes.php`,
  `lists/trailers/index.php`. The page fails if the first file is not there yet.
- **Check:** compare a few trailers with:

```sql
SELECT TOP 20 [Trailer], MAX(ISNULL([Departure], [Arrival])) AS LastMove
FROM DBA.dbo.OrderStops
WHERE [Stop Status] = 'DNE' AND [Stop Type] IN ('PUP', 'DRP') AND ISNULL([Departure], [Arrival]) <= GETDATE()
GROUP BY [Trailer] ORDER BY LastMove DESC;
```
