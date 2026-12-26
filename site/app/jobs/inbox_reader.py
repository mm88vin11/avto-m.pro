"""Read a bounded batch of reply messages over verified IMAP TLS for the PHP job."""
import email
import imaplib
import json
import re
import socket
import ssl
import sys
from email.policy import default
from email.utils import parseaddr

MESSAGE_ID = re.compile(r"<([^<>\s]+@[^<>\s]+)>")

def fetch(client, query, parts):
    status, data = client.uid("fetch", query, parts)
    if status != "OK":
        raise RuntimeError("IMAP FETCH")
    return [part for part in data if isinstance(part, tuple)]

def delivery_failures(message):
    if message.get_content_type() != "multipart/report":
        return []
    original_id = ""
    reports = []
    for part in message.iter_parts():
        kind = part.get_content_type()
        if kind == "message/delivery-status":
            payload = part.get_payload()
            if isinstance(payload, list):
                reports.extend(payload)
        elif kind in ("message/rfc822", "text/rfc822-headers"):
            payload = part.get_payload()
            if isinstance(payload, list) and payload:
                original = payload[0]
            else:
                original = email.message_from_bytes(part.get_payload(decode=True) or b"", policy=default)
            original_id = str(original.get("Message-ID", "")).strip().strip("<>")
    if not original_id:
        return []
    failures = []
    for report in reports:
        status = str(report.get("Status", "")).strip()
        if str(report.get("Action", "")).lower() != "failed" or not re.fullmatch(r"5\.\d{1,3}\.\d{1,3}", status):
            continue
        recipient = str(report.get("Original-Recipient") or report.get("Final-Recipient") or "").partition(";")[2].strip().strip("<>")
        diagnostic = " ".join(str(report.get("Diagnostic-Code", "")).split())
        diagnostic = re.sub(r"\S+@\S+|https?://\S+", "[ссылка или адрес]", diagnostic)
        if recipient:
            failures.append(dict(message_id=original_id, recipient=recipient, status=status, diagnostic=diagnostic[:300]))
    return failures


def message_references(header):
    direct = " ".join(str(value) for value in header.get_all("In-Reply-To", []))
    parents = " ".join(str(value) for value in header.get_all("References", []))
    return list(dict.fromkeys(MESSAGE_ID.findall(direct) + MESSAGE_ID.findall(parents)[::-1]))[:24]


def read_batch(config):
    # Older Python versions on shared hosting lack the IMAP timeout argument.
    socket.setdefaulttimeout(8)
    with imaplib.IMAP4_SSL(config["host"], ssl_context=ssl.create_default_context()) as client:
        client.login(config["user"], config["pass"])
        status, _ = client.select("INBOX", readonly=True)
        if status != "OK":
            raise RuntimeError("IMAP SELECT")
        def value(key):
            return int(client.response(key)[1][0])
        valid, next_uid = value("UIDVALIDITY"), value("UIDNEXT")
        previous = config.get("cursor") or {}
        last = previous.get("uid", 0) if previous.get("valid") == valid else 0
        end = min(next_uid - 1, last + 100)
        messages = []
        failures = []
        if end > last:
            headers = fetch(client, f"{last+1}:{end}", "(UID RFC822.SIZE BODY.PEEK[HEADER.FIELDS (SUBJECT FROM CONTENT-TYPE IN-REPLY-TO REFERENCES AUTO-SUBMITTED)])")
            for meta, raw in headers:
                header = email.message_from_bytes(raw, policy=default)
                subject = str(header.get("Subject", ""))
                tag = re.search(r"\[AVM-\d+-[0-9a-f]{16}\]", subject)
                refs = message_references(header)
                report = header.get_content_type() == "multipart/report"
                if not report and str(header.get("Auto-Submitted", "no")).lower() != "no":
                    continue
                if not tag and not refs and not report:
                    continue
                uid = int(re.search(rb"\bUID (\d+)", meta).group(1))
                size = int(re.search(rb"RFC822.SIZE (\d+)", meta).group(1))
                content = ""
                if size <= 512000:
                    parts = fetch(client, str(uid), "(BODY.PEEK[])")
                    if not parts:
                        continue
                    message = email.message_from_bytes(parts[0][1], policy=default)
                    if report:
                        failures.extend(delivery_failures(message))
                        continue
                    part = message.get_body(preferencelist=("plain", "html"))
                    if part:
                        content = part.get_content()
                        if part.get_content_subtype() == "html":
                            from html import unescape
                            content = unescape(re.sub(r"<[^>]*>", "", content))
                if report:
                    continue
                messages.append(dict(uid=uid, tag=tag.group() if tag else "", refs=refs,
                    sender=parseaddr(str(header.get("From", "")))[1], body=content[:8000]))
        return dict(valid=valid, uid=end, messages=messages, failures=failures)

if __name__ == "__main__":
    try:
        print(json.dumps(read_batch(json.load(sys.stdin)), ensure_ascii=False))
    except Exception:
        sys.exit(1)
