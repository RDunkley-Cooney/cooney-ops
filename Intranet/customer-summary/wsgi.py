"""
WSGI entry point for deploying this app under Apache (mod_wsgi) or Gunicorn.

mod_wsgi looks for a module-level callable named `application` by convention;
Gunicorn is pointed at `wsgi:application` on the command line. Both just need
the underlying Flask app object, which server.py already builds and loads
data into at import time.

The SQL connection is configured with ORDERS_DB_* environment variables set
before the web server process starts (see deploy/customer-summary.service)
rather than by editing this file.
"""
from server import app as application
