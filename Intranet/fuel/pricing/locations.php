<?php
require_once __DIR__ . '/../../includes/functions.php';   // a direct request for this file needs a login too
// The fixed list of price "locations" a dbo.FuelPrice row can be for. The reports look a
// price up by purchase date AND one of these names (see fuel_price_lookup_sql() in
// fuel/summary/api/data.php), so they're a dropdown rather than free text -- a typo'd name
// would silently never match anything.
return [
    'Belleville Yard',
    'Branford Yard',
    'FCA Weekly',
    'FCA Monthly',
    'Broker Yard',
    'Broker Cardlock',
];
