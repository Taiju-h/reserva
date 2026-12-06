"""Restore the existing SMTP2GO Postfix relay using its official EU endpoint."""
import datetime
import json
import os
from pathlib import Path
import re
import shutil
import smtplib
import ssl
import subprocess
import sys
import time


def run(*args):
    return subprocess.run(args, check=True, capture_output=True, text=True, timeout=15).stdout.strip()


def config(name):
    return run("postconf", "-h", name)


def main():
    old_relay = config("relayhost")
    host = "mail-eu2.smtp2go.com"
    new_relay = f"[{host}]:587"
    if old_relay == new_relay:
        print("Host mail repair: official SMTP2GO relay already selected")
        return
    if old_relay not in ("[relay.smtp2go.com]:587", "relay.smtp2go.com:587"):
        raise ValueError("Unexpected existing relay")
    old_map = config("smtp_sasl_password_maps")
    maps = re.split(r"[,\s]+", old_map)
    if not all(re.fullmatch(r"hash:/etc/postfix/[A-Za-z0-9_.-]+", item) for item in maps):
        raise ValueError("Unexpected password map configuration")
    if config("smtp_sasl_auth_enable") != "yes":
        raise ValueError("SMTP authentication is disabled")

    credentials = ""
    for item in maps:
        for key in (old_relay, "relay.smtp2go.com:587", "[relay.smtp2go.com]:587", "relay.smtp2go.com"):
            probe = subprocess.run(["postmap", "-q", key, item], capture_output=True, text=True, timeout=4)
            if probe.returncode == 0 and ":" in probe.stdout:
                credentials = probe.stdout.strip()
                break
        if credentials:
            break
    if not credentials or "\n" in credentials:
        raise ValueError("The existing relay credential could not be resolved")
    username, password = credentials.split(":", 1)
    with smtplib.SMTP(host, 587, timeout=6) as server:
        server.ehlo()
        server.starttls(context=ssl.create_default_context())
        server.ehlo()
        server.login(username, password)
        server.noop()
    print("Host mail repair: official SMTP2GO relay authenticated over TLS")

    config_dir = Path("/etc/postfix")
    main_config = config_dir / "main.cf"
    backup_dir = Path("storage/deploy-backups")
    suffix = datetime.datetime.now(datetime.timezone.utc).strftime("%Y%m%dT%H%M%S")
    backup = backup_dir / f"postfix-main-{suffix}.cf"
    os.umask(0o077)
    shutil.copyfile(main_config, backup)
    relay_map = config_dir / "hanamaru_smtp2go_relay"
    if relay_map.exists() or relay_map.with_suffix(".db").exists():
        raise ValueError("Replacement map already exists")
    relay_map.write_text(new_relay + " " + credentials + "\n")
    try:
        run("postmap", "hash:" + str(relay_map))
        run("postconf", "-e", "relayhost=" + new_relay,
            "smtp_sasl_password_maps=hash:" + str(relay_map) + ", " + old_map)
        run("postfix", "check")
        run("postfix", "reload")
    except Exception:
        shutil.copyfile(backup, main_config)
        run("postfix", "reload")
        relay_map.unlink(missing_ok=True)
        relay_map.with_suffix(".db").unlink(missing_ok=True)
        raise

    retried = 0
    pending = run("postqueue", "-j")
    for line in pending.splitlines():
        mail = json.loads(line)
        if (mail.get("sender") == "info@uzero.style" and mail.get("queue_name") == "deferred" and
                time.time() - mail.get("arrival_time", 0) < 86400):
            run("postqueue", "-i", mail["queue_id"])
            retried += 1
    print(f"Host mail repair: relay updated, recent application queue retries={retried}")


if __name__ == "__main__":
    try:
        main()
    except smtplib.SMTPResponseException as err:
        print(f"Host mail repair: SMTP check failed ({err.smtp_code})", file=sys.stderr)
        sys.exit(1)
    except (OSError, ValueError, subprocess.SubprocessError) as err:
        print(f"Host mail repair: stopped ({type(err).__name__})", file=sys.stderr)
        sys.exit(1)
