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


class RelaySetupError(Exception):
    pass


def main():
    old_relay = config("relayhost")
    host = "mail-eu2.smtp2go.com"
    new_relay = f"[{host}]:587"
    if old_relay == new_relay:
        print("Host mail repair: official SMTP2GO relay already selected")
        return
    if old_relay not in ("[relay.smtp2go.com]:587", "relay.smtp2go.com:587"):
        raise RelaySetupError("unexpected existing relay form")
    old_map = config("smtp_sasl_password_maps")
    maps = re.split(r"[,\s]+", old_map)
    if not all(re.fullmatch(r"hash:/etc/(?:postfix|mail)/(?:[A-Za-z0-9_.-]+/)*[A-Za-z0-9_.-]+", item) for item in maps):
        raise RelaySetupError("unsupported password map form")

    credentials = ""
    for item in maps:
        for key in (old_relay, "relay.smtp2go.com:587", "[relay.smtp2go.com]:587", "relay.smtp2go.com",
                    "[mail.smtp2go.com]:587", "mail.smtp2go.com:587", "mail.smtp2go.com", "[mail.smtp2go.com]",
                    "info@uzero.style", "@uzero.style"):
            probe = subprocess.run(["postmap", "-q", key, item], capture_output=True, text=True, timeout=4)
            if probe.returncode == 0 and ":" in probe.stdout:
                credentials = probe.stdout.strip()
                break
        if credentials:
            break
    if not credentials:
        known = set()
        count=0
        for item in maps:
            for entry in run("postmap", "-s", item).splitlines():
                parts = entry.split(None, 1)
                if len(parts) != 2:
                    continue
                key, value = parts
                count+=1
                if re.fullmatch(r"\[?[a-z0-9.-]+\.smtp2go\.com\]?(?::\d+)?", key, re.I) and ":" in value:
                    known.add(value)
        if len(known) == 1:
            credentials = known.pop()
        else:
            print(f"Host mail repair: map_entries={count} matching_provider_entries={len(known)}")
    if "\n" in credentials:
        raise RelaySetupError("invalid existing credential record")
    with smtplib.SMTP(host, 587, timeout=6) as server:
        server.ehlo()
        server.starttls(context=ssl.create_default_context())
        server.ehlo()
        if credentials:
            username, password = credentials.split(":", 1)
            server.login(username, password)
            print("Host mail repair: official SMTP2GO relay authenticated over TLS")
        else:
            mail_code, _ = server.mail("info@uzero.style")
            recipient_code = server.rcpt("postmaster@gmail.com")[0] if mail_code == 250 else 0
            server.rset()
            if (mail_code, recipient_code) != (250, 250):
                raise RelaySetupError(f"no matching SMTP credential or existing IP authorization ({mail_code}/{recipient_code})")
            print("Host mail repair: existing IP authorization accepted over TLS")

    config_dir = Path("/etc/postfix")
    main_config = config_dir / "main.cf"
    backup_dir = Path("storage/deploy-backups")
    suffix = datetime.datetime.now(datetime.timezone.utc).strftime("%Y%m%dT%H%M%S")
    backup = backup_dir / f"postfix-main-{suffix}.cf"
    os.umask(0o077)
    shutil.copyfile(main_config, backup)
    relay_map = config_dir / "hanamaru_smtp2go_relay"
    if credentials and (relay_map.exists() or relay_map.with_suffix(".db").exists()):
        raise RelaySetupError("replacement map already exists")
    try:
        if credentials:
            relay_map.write_text(new_relay + " " + credentials + "\n")
            run("postmap", "hash:" + str(relay_map))
            run("postconf", "-e", "relayhost=" + new_relay, "smtp_sasl_auth_enable=yes",
                "smtp_sasl_password_maps=hash:" + str(relay_map) + ", " + old_map)
        else:
            run("postconf", "-e", "relayhost=" + new_relay)
        run("postfix", "check")
        run("postfix", "reload")
    except Exception:
        shutil.copyfile(backup, main_config)
        run("postfix", "reload")
        if credentials:
            relay_map.unlink(missing_ok=True)
            relay_map.with_suffix(".db").unlink(missing_ok=True)
        raise
    marker = "storage/host-mail-relay-verified"
    try:
        os.close(os.open(marker, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o640))
    except FileExistsError:
        if not Path(marker).is_file() or Path(marker).is_symlink():
            raise RelaySetupError("unexpected relay marker file")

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
    except RelaySetupError as err:
        print(f"Host mail repair: {err}", file=sys.stderr)
        sys.exit(1)
    except (OSError, ValueError, subprocess.SubprocessError) as err:
        print(f"Host mail repair: stopped ({type(err).__name__})", file=sys.stderr)
        sys.exit(1)
