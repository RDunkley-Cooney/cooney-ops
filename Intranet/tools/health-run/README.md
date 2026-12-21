# Run now on Server health

The Server health page (IT > Data Check > Server health) has a Run now button. The page runs no commands: the button only leaves a request file,
and root does the scan. Install once on the Intranet server (as root / with sudo):

```
sudo mkdir -p /var/lib/intranet-health/request
sudo chown root:www-data /var/lib/intranet-health/request
sudo chmod 770 /var/lib/intranet-health/request
sudo cp intranet-health-run.path intranet-health-run.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now intranet-health-run.path
```

Check: `systemctl status intranet-health-run.path` should say "active (waiting)".
Test by hand: `sudo -u www-data touch /var/lib/intranet-health/request/run` and, a few seconds later, `journalctl -u intranet-health-run.service -n 20`; the file should be gone and status.json newer.

Notes
- The hourly run (cron / timer) is unchanged. The path unit only adds runs on request.
- If the collector lives somewhere other than /usr/local/sbin/intranet-health.php or PHP is not at /usr/bin/php, edit ExecStart in the .service file (the page header of health.php names that path).
- /var/lib/intranet-health must stay readable by www-data (see the message on the Server health page if it is not); only the request folder needs to be writable.
