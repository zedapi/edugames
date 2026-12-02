"""Proves the broadcast channel end to end against a running host.

What no other check covers: that a real session can authorize a private channel
through the throttled /broadcasting/auth, that Reverb accepts the resulting
signature, and that an event published the way Laravel publishes it arrives on
that channel. The guard verifier proves the handshake; this proves the channel.

    BASE=https://edugames.uz \
    REVERB_APP_KEY=... REVERB_APP_SECRET=... REVERB_APP_ID=... \
    PUBLISH_URL=http://127.0.0.1:8080 \
    LOGIN_USER=... LOGIN_PASSWORD=... \
    python3 scripts/verify-realtime-channels.py

Host-run, not CI: it needs a live host, a real account and `requests` plus
`websocket-client`. The event it publishes is named `realtime.proof`, which no
frontend listens for, so an open tab of that account reacts to nothing.

Exit 0 = every step holds. Exit 1 = one does not.
"""

import hashlib, hmac, json, os, re, sys, time, urllib.parse

import requests
import websocket

BASE = os.environ["BASE"].rstrip("/")
HOST = urllib.parse.urlparse(BASE).hostname
KEY = os.environ["REVERB_APP_KEY"]
SECRET = os.environ["REVERB_APP_SECRET"]
APP_ID = os.environ["REVERB_APP_ID"]
PUBLISH = os.environ["PUBLISH_URL"]
USER = os.environ["LOGIN_USER"]
PASSWORD = os.environ["LOGIN_PASSWORD"]

s = requests.Session()
s.headers["User-Agent"] = "ac5-proof/1.0"

print("verify-realtime-channels: %s" % BASE)


def step(label, ok, detail=""):
    print("  %-4s %s%s" % ("ok" if ok else "FAIL", label, (" — " + detail) if detail else ""))
    if not ok:
        sys.exit(1)

LOCALE = os.environ.get("LOCALE", "uz")

r = s.get("%s/%s/login" % (BASE, LOCALE), timeout=20)
token = re.search(r'name="csrf-token" content="([^"]+)"', r.text)
step("login page reached", r.status_code == 200 and token is not None, "HTTP %s" % r.status_code)

r = s.post("%s/%s/login" % (BASE, LOCALE),
           data={"_token": token.group(1), "username": USER, "password": PASSWORD},
           headers={"Referer": "%s/%s/login" % (BASE, LOCALE)}, timeout=20, allow_redirects=True)
step("logged in", r.status_code == 200 and "/login" not in r.url, "landed on %s" % r.url)

channel = re.search(r"users\.(\d+)\.notifications", r.text)
if channel is None:
    r = s.get("%s/%s/dashboard" % (BASE, LOCALE), timeout=20)
    channel = re.search(r"users\.(\d+)\.notifications", r.text)
step("the page publishes the viewer's notification channel", channel is not None)
CHANNEL = "private-users.%s.notifications" % channel.group(1)

page_key = re.search(r'name="reverb-key" content="([^"]+)"', r.text)
step("the page publishes the app key the guard renders", page_key is not None and page_key.group(1) == KEY)

ws = websocket.create_connection(
    "wss://%s/app/%s?protocol=7&client=js&version=8.5.0&flash=false" % (HOST, KEY),
    header=["Origin: " + BASE], timeout=20)
established = json.loads(ws.recv())
step("websocket established through the guard", established.get("event") == "pusher:connection_established")
socket_id = json.loads(established["data"])["socket_id"]

csrf = re.search(r'name="csrf-token" content="([^"]+)"', r.text).group(1)
auth = s.post(BASE + "/broadcasting/auth",
              data={"channel_name": CHANNEL, "socket_id": socket_id},
              headers={"X-CSRF-TOKEN": csrf, "X-Requested-With": "XMLHttpRequest",
                       "Referer": "%s/%s/dashboard" % (BASE, LOCALE)}, timeout=20)
step("the throttled /broadcasting/auth authorized the viewer's own channel", auth.status_code == 200,
     "HTTP %s" % auth.status_code)

other = s.post(BASE + "/broadcasting/auth",
               data={"channel_name": "private-users.%d.notifications" % (int(channel.group(1)) + 1),
                     "socket_id": socket_id},
               headers={"X-CSRF-TOKEN": csrf, "X-Requested-With": "XMLHttpRequest",
                        "Referer": "%s/%s/dashboard" % (BASE, LOCALE)}, timeout=20)
step("it refused another user's channel", other.status_code == 403, "HTTP %s" % other.status_code)

ws.send(json.dumps({"event": "pusher:subscribe",
                    "data": {"auth": auth.json()["auth"], "channel": CHANNEL}}))
deadline = time.time() + 15
subscribed = False
while time.time() < deadline:
    frame = json.loads(ws.recv())
    if frame.get("event") == "pusher_internal:subscription_succeeded" and frame.get("channel") == CHANNEL:
        subscribed = True
        break
step("the private channel subscription was accepted", subscribed)

payload = json.dumps({"name": "realtime.proof", "channel": CHANNEL,
                      "data": json.dumps({"action": "created", "unreadCount": 1, "proof": "ac5"})})
body_md5 = hashlib.md5(payload.encode()).hexdigest()
ts = str(int(time.time()))
params = {"auth_key": KEY, "auth_timestamp": ts, "auth_version": "1.0", "body_md5": body_md5}
query = "&".join("%s=%s" % (k, params[k]) for k in sorted(params))
to_sign = "POST\n/apps/%s/events\n%s" % (APP_ID, query)
params["auth_signature"] = hmac.new(SECRET.encode(), to_sign.encode(), hashlib.sha256).hexdigest()
pub = requests.post("%s/apps/%s/events" % (PUBLISH, APP_ID), params=params, data=payload,
                    headers={"Content-Type": "application/json"}, timeout=20)
step("an event was published the way Laravel publishes it", pub.status_code == 200,
     "HTTP %s %s" % (pub.status_code, pub.text[:80]))

deadline = time.time() + 15
got = None
while time.time() < deadline:
    frame = json.loads(ws.recv())
    if frame.get("channel") == CHANNEL and frame.get("event") == "realtime.proof":
        got = json.loads(frame["data"])
        break
step("the subscriber received it on the private channel", got is not None and got.get("proof") == "ac5",
     json.dumps(got) if got else "nothing arrived in 15s")
ws.close()
print("verify-realtime-channels: ok")
