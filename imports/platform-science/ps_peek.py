import sys
sys.path.insert(0, "/opt/ps-consumer")
import ps_consumer as c
import pika, ssl
LIMITS = {"key": 200, "message_id": 100, "event_type": 100, "routing_key": 255, "exchange": 255}
N = int(sys.argv[1]) if len(sys.argv) > 1 else 5
token = c.TokenProvider().get()
params = pika.ConnectionParameters(host=c.AMQP_HOST, port=c.AMQP_PORT, virtual_host=c.AMQP_VHOST,
    credentials=pika.PlainCredentials(c.CLIENT_ID, token),
    ssl_options=pika.SSLOptions(ssl.create_default_context(), server_hostname=c.AMQP_HOST),
    connection_attempts=1, socket_timeout=15)
conn = pika.BlockingConnection(params); ch = conn.channel(); tags = []
try:
    for i in range(N):
        method, props, body = ch.basic_get(queue=c.QUEUE, auto_ack=False)
        if method is None: print("queue empty"); break
        tags.append(method.delivery_tag)
        f = c.message_fields(body, props, method)
        print("--- message %d: %d bytes, type %r" % (i + 1, f["length"], f["event_type"]))
        for k, lim in LIMITS.items():
            v = f[k]
            if v is None: print("  %-12s NULL" % k); continue
            nb = len(v.encode("utf-8"))
            print("  %-12s %3d chars %3d bytes  %r%s" % (k, len(v), nb, v[:90], "  <-- TOO LONG" if nb > lim else ""))
        print("  AMQP message_id=%r type=%r content_type=%r" % (props.message_id, props.type, props.content_type))
finally:
    for t in tags: ch.basic_nack(delivery_tag=t, requeue=True)
    conn.close()
print("All %d message(s) put back on the queue." % len(tags))
