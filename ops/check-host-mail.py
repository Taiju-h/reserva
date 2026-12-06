"""Summarize the Hanamaru relay logs without returning any message or address."""
import collections
from concurrent.futures import ThreadPoolExecutor
import json
import re
import smtplib
import ssl
import subprocess
import sys


def classify(reason):
    reason = reason.lower()
    for pattern, category in (
        (r"sasl authentication failed|invalid credentials|authentication required|authentication unsuccessful", "relay-authentication"),
        (r"verified sender|verify your sender|sender.*not verified|sender address rejected", "sender-authorization"),
        (r"spf|dkim|dmarc|5\.7\.26|unauthenticated email", "recipient-authentication-policy"),
        (r"connection refused|connect to.*timed out|network is unreachable|no route to host", "relay-connection"),
        (r"certificate|starttls|tls is required|tls negotiation", "relay-tls"),
        (r"name service error|host or domain name not found|temporary failure in name resolution", "relay-dns"),
        (r"user unknown|mailbox unavailable|no such user|5\.1\.1", "recipient-address"),
        (r"rate limit|temporarily deferred|try again later|over quota", "rate-limit-or-quota"),
    ):
        if re.search(pattern, reason):
            return category
    return "other"


if sys.argv[1:] == ["--queue"]:
    queue = collections.Counter()
    for line in sys.stdin:
        message = json.loads(line)
        if message.get("sender", "").lower() != "info@uzero.style":
            continue
        for recipient in message.get("recipients", []):
            reason = recipient.get("delay_reason")
            queue[classify(reason) if reason else "pending"] += 1
    print("Host mail queue: " + json.dumps(dict(queue), sort_keys=True))
    raise SystemExit

lines = list(dict.fromkeys(sys.stdin))
tracked_ids = set()
for line in lines:
    match = re.search(r"postfix/cleanup\[\d+\]: ([0-9A-Z]+): message-id=<[a-f0-9]{32}@uzero\.style>", line)
    if match:
        tracked_ids.add(match[1])

deliveries = {}
for line in lines:
    match = re.search(r"postfix/(?:smtp|local|virtual)\[\d+\]: ([0-9A-Z]+): to=<([^>]+)>.*?dsn=([245]\.[0-9]+\.[0-9]+), status=(sent|deferred|bounced)(.*)", line)
    if not match or match[1] not in tracked_ids:
        continue
    queue_id, recipient, dsn, status, reason = match.groups()
    deliveries[(queue_id, recipient)] = (status, dsn, "" if status == "sent" else classify(reason))
print("Host mail: inspected_log_lines=" + str(len(lines)) + " app_messages=" + str(len(tracked_ids)))
for (status, dsn, category), count in sorted(collections.Counter(deliveries.values()).items()):
    print(f"Host mail: status={status} dsn={dsn} category={category or 'accepted'} count={count}")


def config(name):
    return subprocess.run(["postconf", "-h", name], capture_output=True, text=True, timeout=3).stdout.strip()


def probe(port):
    try:
        implicit_tls = port in (443, 465, 8465)
        context = ssl.create_default_context()
        client = smtplib.SMTP_SSL(hostname, port, timeout=3, context=context) if implicit_tls else smtplib.SMTP(hostname, port, timeout=3)
        with client:
            if not implicit_tls:
                client.ehlo()
                client.starttls(context=context)
            client.ehlo()
            return port, "tls-and-auth" if client.has_extn("auth") else "tls"
    except TimeoutError:
        return port, "timeout"
    except ConnectionRefusedError:
        return port, "refused"
    except ssl.SSLError:
        return port, "tls-failed"
    except smtplib.SMTPServerDisconnected as err:
        return port, "timeout" if "timed out" in str(err).lower() else "disconnected"
    except smtplib.SMTPResponseException as err:
        return port, f"smtp-{err.smtp_code}"
    except OSError as err:
        return port, f"os-error-{err.errno}"
    except smtplib.SMTPException:
        return port, "smtp-error"


try:
    relay = config("relayhost")
except (OSError, subprocess.TimeoutExpired):
    relay = ""
match = re.fullmatch(r"\[?([a-z0-9.-]+\.smtp2go\.com)\]?(?::(\d+))?", relay, re.I)
if match:
    hostname = match[1]
    current = int(match[2] or 25)
    sasl_map = config("smtp_sasl_password_maps").split(":", 1)[0]
    sasl_map = sasl_map if sasl_map in ("hash", "lmdb", "static", "regexp", "texthash") else "other"
    print(f"Host relay details: port={current} sasl_map={sasl_map}")
    with ThreadPoolExecutor() as pool:
        for port, state in pool.map(probe, dict.fromkeys([current,2525,8025,80,443,8465])):
            print(f"Host relay probe: port={port} result={state}")
