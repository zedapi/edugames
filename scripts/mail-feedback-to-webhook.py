#!/usr/bin/env python3
"""Postfix pipe handler: turn delivery reports and abuse reports into webhook events.

Reads one raw message on stdin, recognises RFC 3464 delivery status notifications
and RFC 5965 abuse reports, and POSTs the suppressing events to the application's
/webhooks/email-events endpoint. Standard library only.

The recipient is identified by the VERP token the application minted onto the
envelope sender, never by the address the report names: this mailbox accepts mail
from anyone, so a report that carries no token is dropped rather than believed.
Postfix passes the delivered recipient as the first argument (${recipient}).

Install and Postfix wiring: docs/production-operations.md.

Exit codes are read by Postfix: 0 means handled (the message is removed from the
queue), 75 means try again later (the queue keeps it). A message that cannot be
parsed exits 0 on purpose, so a malformed report never loops forever.
"""

import json
import os
import re
import ssl
import sys
import urllib.error
import urllib.request
from email import policy
from email.parser import BytesParser

try:
    import syslog
except ImportError:
    syslog = None

CONFIG_PATH = os.environ.get("EDUGAMES_FEEDBACK_CONFIG", "/etc/edugames/mail-feedback.conf")

EX_OK = 0
EX_TEMPFAIL = 75

MAX_BYTES = 5 * 1024 * 1024

VERP_TOKEN = re.compile(r"^[0-9]{1,12}\.[0-9a-f]{8}\.[0-9a-f]{16}$")


def log(level, message):
    if syslog is None:
        print("edugames-mail-feedback: %s" % message, file=sys.stderr)
        return

    syslog.syslog(level, message)


INFO = syslog.LOG_INFO if syslog else 6
WARNING = syslog.LOG_WARNING if syslog else 4
ERROR = syslog.LOG_ERR if syslog else 3


def load_config():
    config = {"WEBHOOK_URL": "", "WEBHOOK_SECRET": "", "TIMEOUT": "15", "CA_BUNDLE": ""}

    try:
        with open(CONFIG_PATH, "r", encoding="utf-8") as handle:
            for line in handle:
                line = line.strip()
                if not line or line.startswith("#") or "=" not in line:
                    continue
                key, _, value = line.partition("=")
                config[key.strip()] = value.strip().strip('"').strip("'")
    except OSError as error:
        log(ERROR, "config unreadable: %s" % error)

    for key in config:
        config[key] = os.environ.get("EDUGAMES_" + key, config[key])

    return config


def address_of(raw):
    if not raw:
        return ""
    value = str(raw).strip()
    if ";" in value:
        value = value.split(";", 1)[1].strip()
    value = value.strip("<>").strip()
    return value if "@" in value else ""


def token_of(raw):
    """The VERP extension of one address, when it is one this application minted."""
    value = address_of(raw)
    if not value:
        return ""

    local, _, _domain = value.rpartition("@")
    _, plus, extension = local.partition("+")
    if not plus:
        return ""

    extension = extension.strip().lower()
    return extension if VERP_TOKEN.match(extension) else ""


def first_token(*candidates):
    for candidate in candidates:
        token = token_of(candidate)
        if token:
            return token
    return ""


def delivered_token(message, delivered_to):
    """The token from the address this report was delivered to."""
    return first_token(
        delivered_to,
        message.get("X-Original-To"),
        message.get("Delivered-To"),
        message.get("To"),
    )


def embedded_token(message):
    """The token from the returned copy of the original message's envelope sender."""
    for part in message.walk():
        if part.get_content_type() not in ("message/rfc822", "text/rfc822-headers"):
            continue

        payload = part.get_payload()
        inner = payload[0] if isinstance(payload, list) and payload else None
        if inner is None:
            continue

        token = first_token(inner.get("Return-Path"), inner.get("X-Original-To"))
        if token:
            return token

    return ""


def event_for_status(status):
    if status.startswith("4."):
        return None
    if status.startswith("5.1.1") or status.startswith("5.1.10") or status.startswith("5.1.2"):
        return "invalid"
    if status.startswith("5.7."):
        return "blocked"
    if status.startswith("5."):
        return "hard_bounce"
    return None


def delivery_status_events(message, token):
    events = []

    for part in message.walk():
        if part.get_content_type() != "message/delivery-status":
            continue

        payload = part.get_payload()
        if not isinstance(payload, list):
            continue

        for group in payload:
            action = str(group.get("Action", "")).strip().lower()
            if action != "failed":
                continue

            status = str(group.get("Status", "")).strip()
            event = event_for_status(status)
            if event is None:
                continue

            if not token:
                log(WARNING, "delivery report carries no VERP token, dropping")
                return []

            reason = str(group.get("Diagnostic-Code", "")).strip().replace("\n", " ")
            events.append({"event": event, "token": token, "reason": reason[:255] or status})

    return events


def feedback_report_events(message, token):
    for part in message.walk():
        if part.get_content_type() != "message/feedback-report":
            continue

        payload = part.get_payload()
        report = payload[0] if isinstance(payload, list) and payload else part

        if str(report.get("Feedback-Type", "")).strip().lower() != "abuse":
            return []

        # A feedback loop posts to one fixed mailbox, so the token comes from the
        # returned copy of the offending message rather than from the recipient.
        complaint = first_token(report.get("Original-Mail-From")) or embedded_token(message) or token

        if not complaint:
            log(WARNING, "abuse report carries no VERP token, dropping")
            return []

        return [{"event": "spam", "token": complaint, "reason": "feedback loop"}]

    return []


def post(config, events):
    url = config["WEBHOOK_URL"]
    secret = config["WEBHOOK_SECRET"]

    if not url or not secret:
        log(ERROR, "WEBHOOK_URL or WEBHOOK_SECRET missing, deferring")
        return EX_TEMPFAIL

    request = urllib.request.Request(
        url,
        data=json.dumps(events).encode("utf-8"),
        headers={
            "Content-Type": "application/json",
            "Accept": "application/json",
            "X-Webhook-Secret": secret,
            "User-Agent": "edugames-mail-feedback/1",
        },
        method="POST",
    )

    context = ssl.create_default_context(cafile=config["CA_BUNDLE"] or None)

    try:
        with urllib.request.urlopen(request, timeout=int(config["TIMEOUT"]), context=context) as response:
            log(INFO, "posted %d event(s), http %d" % (len(events), response.status))
            return EX_OK
    except urllib.error.HTTPError as error:
        # 408 and 429 are the endpoint asking for this same message later, not a
        # refusal of it. A bounce wave is exactly when the endpoint's own ceiling is
        # reached, and dropping there loses the suppressions that matter most.
        if error.code in (408, 429):
            log(ERROR, "http %d, deferring" % error.code)
            return EX_TEMPFAIL

        # 403 is a wrong secret and 404 an unset one: both are configuration, not
        # transport, so retrying the same message forever would not fix them.
        if 400 <= error.code < 500:
            log(ERROR, "permanent http %d, dropping" % error.code)
            return EX_OK

        log(ERROR, "http %d, deferring" % error.code)
        return EX_TEMPFAIL
    except Exception as error:  # noqa: BLE001 - any transport failure defers
        log(ERROR, "post failed (%s), deferring" % error)
        return EX_TEMPFAIL


def main():
    if syslog is not None:
        syslog.openlog("edugames-mail-feedback", syslog.LOG_PID, syslog.LOG_MAIL)

    delivered_to = sys.argv[1] if len(sys.argv) > 1 else ""

    raw = sys.stdin.buffer.read(MAX_BYTES + 1)

    if len(raw) > MAX_BYTES:
        log(WARNING, "report larger than %d bytes, dropping" % MAX_BYTES)
        return EX_OK

    try:
        message = BytesParser(policy=policy.default).parsebytes(raw)
    except Exception as error:  # noqa: BLE001 - an unparsable report must not loop
        log(WARNING, "unparsable report (%s), dropping" % error)
        return EX_OK

    token = delivered_token(message, delivered_to)
    events = delivery_status_events(message, token) or feedback_report_events(message, token)

    if not events:
        log(INFO, "no suppressing event in report, dropping")
        return EX_OK

    return post(load_config(), events)


if __name__ == "__main__":
    sys.exit(main())
