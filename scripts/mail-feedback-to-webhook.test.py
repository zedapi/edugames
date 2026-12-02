#!/usr/bin/env python3
"""Self-test for mail-feedback-to-webhook.py. Run it before the handler goes live.

    python3 scripts/mail-feedback-to-webhook.test.py

Starts a throwaway HTTP receiver, feeds saved delivery and abuse reports through
the handler, and asserts both the events it posts and the exit code it returns.
Standard library only; it never touches the real webhook or the mail queue.
"""

import json
import os
import subprocess
import sys
import threading
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path

SCRIPT = Path(__file__).with_name("mail-feedback-to-webhook.py")
PORT = 18899
SECRET = "self-test-secret"

# Shaped like a real token but never verified here: the handler only checks the
# shape, and the application rejects a token whose MAC does not verify.
TOKEN = "33462.1a2b3c4d.0011223344556677"
VERP = "bounce+%s@edugames.uz" % TOKEN

received = []
next_status = [200]


class Receiver(BaseHTTPRequestHandler):
    def do_POST(self):
        body = self.rfile.read(int(self.headers.get("Content-Length", "0")))
        received.append(
            {
                "path": self.path,
                "secret": self.headers.get("X-Webhook-Secret"),
                "body": json.loads(body.decode("utf-8")),
            }
        )
        self.send_response(next_status[0])
        self.send_header("Content-Type", "application/json")
        self.end_headers()
        self.wfile.write(b'{"ok":true}')

    def log_message(self, *args):
        pass


HARD_BOUNCE = b"""From: MAILER-DAEMON@mail.edugames.uz
To: %s
Subject: Undelivered Mail Returned to Sender
Content-Type: multipart/report; report-type=delivery-status; boundary="B1"
MIME-Version: 1.0

--B1
Content-Type: text/plain; charset=us-ascii

This is the mail system at host mail.edugames.uz.

--B1
Content-Type: message/delivery-status

Reporting-MTA: dns; mail.edugames.uz

Final-Recipient: rfc822; nobody@example.com
Original-Recipient: rfc822;nobody@example.com
Action: failed
Status: 5.1.1
Diagnostic-Code: smtp; 550 5.1.1 <nobody@example.com>: Recipient address rejected: User unknown

--B1
Content-Type: message/rfc822

Return-Path: <%s>
From: admin@edugames.uz
To: nobody@example.com
Subject: Yangiliklar

body

--B1--
""" % (VERP.encode(), VERP.encode())

DIAGNOSTIC = "smtp; 550 5.1.1 <nobody@example.com>: Recipient address rejected: User unknown"

SOFT_BOUNCE = HARD_BOUNCE.replace(b"Status: 5.1.1", b"Status: 4.4.1").replace(
    b"Action: failed", b"Action: delayed"
)
BLOCKED = HARD_BOUNCE.replace(b"Status: 5.1.1", b"Status: 5.7.1")
GENERIC_HARD = HARD_BOUNCE.replace(b"Status: 5.1.1", b"Status: 5.2.2")

# A report an outsider can post into the mailbox: it names a victim but carries
# no envelope-sender token, so nothing may be suppressed on its word.
FORGED_BOUNCE = HARD_BOUNCE.replace(VERP.encode(), b"bounce@edugames.uz").replace(
    b"nobody@example.com", b"victim@example.com"
)

ABUSE_REPORT = b"""From: fbl@mailprovider.test
To: fbl@edugames.uz
Subject: FW: Yangiliklar
Content-Type: multipart/report; report-type=feedback-report; boundary="B2"
MIME-Version: 1.0

--B2
Content-Type: text/plain; charset=us-ascii

This is an email abuse report.

--B2
Content-Type: message/feedback-report

Feedback-Type: abuse
User-Agent: SomeGenerator/1.0
Version: 1
Original-Mail-From: %s
Original-Rcpt-To: reader@mailprovider.test

--B2
Content-Type: message/rfc822

Return-Path: <%s>
From: admin@edugames.uz
To: reader@mailprovider.test
Subject: Yangiliklar

body

--B2--
""" % (VERP.encode(), VERP.encode())

# Providers differ: some omit Original-Mail-From and only return the headers of
# the offending message, where the Return-Path still carries the token.
ABUSE_EMBEDDED_ONLY = ABUSE_REPORT.replace(b"Original-Mail-From: %s\n" % VERP.encode(), b"")

FORGED_ABUSE = ABUSE_REPORT.replace(VERP.encode(), b"bounce@edugames.uz").replace(
    b"reader@mailprovider.test", b"victim@example.com"
)

NOT_SPAM_REPORT = ABUSE_REPORT.replace(b"Feedback-Type: abuse", b"Feedback-Type: not-spam")

ORDINARY_MAIL = b"""From: someone@example.com
To: bounce@edugames.uz
Subject: hello

Just a normal message.
"""


def run(raw, url=None, secret=SECRET, recipient=None):
    env = dict(os.environ)
    env["EDUGAMES_FEEDBACK_CONFIG"] = str(Path(__file__).with_name("does-not-exist.conf"))
    env["EDUGAMES_WEBHOOK_URL"] = url if url is not None else "http://127.0.0.1:%d/webhooks/email-events" % PORT
    env["EDUGAMES_WEBHOOK_SECRET"] = secret
    env["EDUGAMES_TIMEOUT"] = "5"

    argv = [sys.executable, str(SCRIPT)]
    if recipient is not None:
        argv.append(recipient)

    return subprocess.run(argv, input=raw, env=env, capture_output=True).returncode


def main():
    server = HTTPServer(("127.0.0.1", PORT), Receiver)
    threading.Thread(target=server.serve_forever, daemon=True).start()

    failures = []

    def case(label, raw, expected_code, expected_events, **kwargs):
        received.clear()
        code = run(raw, **kwargs)
        posted = received[0]["body"] if received else []
        ok = code == expected_code and posted == expected_events
        if received:
            ok = ok and received[0]["secret"] == kwargs.get("secret", SECRET)
        if not ok:
            failures.append(label)
        print(
            "%-46s %s%s"
            % (label, "ok" if ok else "FAIL", "" if ok else "  -> exit %d, %s" % (code, json.dumps(posted)))
        )

    case(
        "hard bounce 5.1.1 -> invalid",
        HARD_BOUNCE,
        0,
        [{"event": "invalid", "token": TOKEN, "reason": DIAGNOSTIC}],
    )
    case(
        "policy reject 5.7.1 -> blocked",
        BLOCKED,
        0,
        [{"event": "blocked", "token": TOKEN, "reason": DIAGNOSTIC}],
    )
    case(
        "other 5.x.x -> hard_bounce",
        GENERIC_HARD,
        0,
        [{"event": "hard_bounce", "token": TOKEN, "reason": DIAGNOSTIC}],
    )
    case(
        "token from ${recipient} argument",
        FORGED_BOUNCE,
        0,
        [{"event": "invalid", "token": TOKEN, "reason": DIAGNOSTIC.replace("nobody@", "victim@")}],
        recipient=VERP,
    )
    case("soft bounce 4.4.1 -> nothing posted", SOFT_BOUNCE, 0, [])
    case("forged bounce, no token -> nothing posted", FORGED_BOUNCE, 0, [])
    case(
        "abuse report -> spam",
        ABUSE_REPORT,
        0,
        [{"event": "spam", "token": TOKEN, "reason": "feedback loop"}],
    )
    case(
        "abuse report, token only in returned copy",
        ABUSE_EMBEDDED_ONLY,
        0,
        [{"event": "spam", "token": TOKEN, "reason": "feedback loop"}],
    )
    case("forged abuse, no token -> nothing posted", FORGED_ABUSE, 0, [])
    case("not-spam report -> nothing posted", NOT_SPAM_REPORT, 0, [])
    case("ordinary mail -> nothing posted", ORDINARY_MAIL, 0, [])
    case("missing secret -> defer, nothing posted", HARD_BOUNCE, 75, [], secret="")
    case("unreachable webhook -> defer", HARD_BOUNCE, 75, [], url="http://127.0.0.1:9/dead")

    next_status[0] = 500
    received.clear()
    code = run(HARD_BOUNCE)
    ok = code == 75
    failures.append("webhook 500 -> defer") if not ok else None
    print("%-46s %s" % ("webhook 500 -> defer", "ok" if ok else "FAIL"))

    next_status[0] = 403
    received.clear()
    code = run(HARD_BOUNCE)
    ok = code == 0
    failures.append("webhook 403 -> drop, no retry loop") if not ok else None
    print("%-46s %s" % ("webhook 403 -> drop, no retry loop", "ok" if ok else "FAIL"))

    # The endpoint throttles, and a bounce wave is when that ceiling is reached. A
    # dropped 429 loses exactly the suppressions the wave exists to produce.
    for throttled in (429, 408):
        next_status[0] = throttled
        received.clear()
        code = run(HARD_BOUNCE)
        ok = code == 75
        label = "webhook %d -> defer, not dropped" % throttled
        failures.append(label) if not ok else None
        print("%-46s %s" % (label, "ok" if ok else "FAIL"))

    server.shutdown()
    print("\n%s" % ("all passed" if not failures else "failed: " + ", ".join(failures)))

    return 1 if failures else 0


if __name__ == "__main__":
    sys.exit(main())
