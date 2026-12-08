"""Back up the pabsnet server to Backblaze B2.

Each run:
  1. Dumps the databases (MariaDB and Postgres) into /backup/data/databases.
     Copying a running database's files gives a broken copy, so we dump instead.
  2. Uploads everything under /backup/data to the bucket, skipping files that
     are already there and haven't changed since.

Turn on versioning (B2 keeps old versions by default) and a lifecycle rule on
the bucket to decide how long old versions are kept.

Run once by hand:  docker compose run --rm backup now
Preview only:      docker compose run --rm -e DRY_RUN=1 backup now
"""

import fnmatch
import gzip
import logging
import os
import re
import shutil
import subprocess
import sys
import time
from datetime import datetime, timezone
from pathlib import Path

import boto3
from botocore.exceptions import BotoCoreError, ClientError

# --- Configuration (from the environment) ---
B2_KEY_ID = os.environ.get("B2_KEY_ID")
B2_APP_KEY = os.environ.get("B2_APP_KEY")
B2_BUCKET_NAME = os.environ.get("B2_BUCKET_NAME")
B2_ENDPOINT_URL = os.environ.get("B2_ENDPOINT_URL")  # e.g. https://s3.us-west-004.backblazeb2.com

# Everything under this directory is uploaded (host folders are mounted beneath it).
LOCAL_SOURCE_DIR = Path(os.environ.get("LOCAL_SOURCE_DIR", "/backup/data"))
# Database dumps are written here, inside the source directory, so they get uploaded too.
DUMP_DIR = Path(os.environ.get("DUMP_DIR", str(LOCAL_SOURCE_DIR / "databases")))

# Where in the bucket the backup goes. Always ends with "/".
REMOTE_DEST_PREFIX = os.environ.get("REMOTE_DEST_PREFIX", "pabsnet/").strip("/") + "/"

# File or folder names (glob patterns) to skip anywhere in the tree.
EXCLUDE = [
    p.strip()
    for p in os.environ.get(
        "EXCLUDE", ".git,node_modules,__pycache__,.cache,.DS_Store,*.sock"
    ).split(",")
    if p.strip()
]

# Pause after each upload, in seconds, to go easy on the server's bandwidth.
UPLOAD_DELAY_SECONDS = float(os.environ.get("UPLOAD_DELAY_SECONDS", 0))
# DRY_RUN=1 logs what would be uploaded without uploading or dumping anything.
DRY_RUN = os.environ.get("DRY_RUN", "").lower() in ("1", "true", "yes")

# Databases. Leave a host empty to skip that database.
MARIADB_HOST = os.environ.get("MARIADB_HOST", "")
MARIADB_USER = os.environ.get("MARIADB_USER", "root")
MARIADB_PASSWORD = os.environ.get("MARIADB_PASSWORD", "")
POSTGRES_HOST = os.environ.get("POSTGRES_HOST", "")
POSTGRES_USER = os.environ.get("POSTGRES_USER", "postgres")
POSTGRES_PASSWORD = os.environ.get("POSTGRES_PASSWORD", "")

logging.basicConfig(
    level=logging.INFO,
    format="%(asctime)s - %(levelname)s - %(message)s",
    stream=sys.stdout,
)
log = logging.getLogger("backup")


def region_from_endpoint(endpoint: str) -> str:
    """B2 signs requests with the region in its endpoint (s3.<region>.backblazeb2.com)."""
    match = re.search(r"s3\.([a-z0-9-]+)\.backblazeb2\.com", endpoint or "")
    return match.group(1) if match else os.environ.get("B2_REGION", "us-east-1")


def create_s3_client():
    missing = [
        name
        for name, value in [
            ("B2_KEY_ID", B2_KEY_ID),
            ("B2_APP_KEY", B2_APP_KEY),
            ("B2_BUCKET_NAME", B2_BUCKET_NAME),
            ("B2_ENDPOINT_URL", B2_ENDPOINT_URL),
        ]
        if not value
    ]
    if missing:
        raise EnvironmentError(f"Missing environment variables: {', '.join(missing)}")

    return boto3.client(
        "s3",
        endpoint_url=B2_ENDPOINT_URL,
        aws_access_key_id=B2_KEY_ID,
        aws_secret_access_key=B2_APP_KEY,
        region_name=region_from_endpoint(B2_ENDPOINT_URL),
    )


# --- Database dumps ---

def dump_to_gzip(name: str, command: list[str], env: dict) -> bool:
    """Run a dump command and gzip its output to DUMP_DIR/<name>.sql.gz.

    Writes to a temporary file first, so a failed dump never replaces the last good one.
    """
    target = DUMP_DIR / f"{name}.sql.gz"
    partial = target.with_suffix(".gz.partial")
    log.info(f"Dumping {name} ...")
    if DRY_RUN:
        log.info(f"[dry run] would run: {' '.join(command)} > {target}")
        return True

    DUMP_DIR.mkdir(parents=True, exist_ok=True)
    try:
        with gzip.open(partial, "wb") as out:
            proc = subprocess.Popen(
                command,
                stdout=subprocess.PIPE,
                stderr=subprocess.PIPE,
                env={**os.environ, **env},
            )
            shutil.copyfileobj(proc.stdout, out)
            stderr = proc.stderr.read().decode(errors="replace").strip()
            if proc.wait() != 0:
                raise RuntimeError(stderr or f"exit code {proc.returncode}")
        partial.replace(target)
        log.info(f"Dumped {name}: {target.stat().st_size / 1_048_576:.1f} MiB")
        return True
    except Exception as e:
        log.error(f"Dump of {name} failed: {e}")
        partial.unlink(missing_ok=True)
        return False


def dump_databases() -> int:
    """Dump each configured database. Returns the number of failures."""
    failures = 0
    if MARIADB_HOST:
        ok = dump_to_gzip(
            "mariadb-all",
            [
                "mariadb-dump",
                f"--host={MARIADB_HOST}",
                f"--user={MARIADB_USER}",
                "--all-databases",
                "--single-transaction",  # consistent snapshot without locking InnoDB tables
                "--routines",
                "--events",
                "--triggers",
                "--skip-ssl",
            ],
            {"MYSQL_PWD": MARIADB_PASSWORD},
        )
        failures += not ok
    if POSTGRES_HOST:
        ok = dump_to_gzip(
            "postgres-all",
            ["pg_dumpall", f"--host={POSTGRES_HOST}", f"--username={POSTGRES_USER}", "--clean", "--if-exists"],
            {"PGPASSWORD": POSTGRES_PASSWORD},
        )
        failures += not ok
    return failures


# --- File upload ---

def is_excluded(name: str) -> bool:
    return any(fnmatch.fnmatch(name, pattern) for pattern in EXCLUDE)


def local_files():
    """Yield every regular file under LOCAL_SOURCE_DIR, skipping excluded names and symlinks."""
    for root, dirs, files in os.walk(LOCAL_SOURCE_DIR, followlinks=False):
        dirs[:] = sorted(d for d in dirs if not is_excluded(d))
        for name in sorted(files):
            if is_excluded(name) or name.endswith(".partial"):
                continue
            path = Path(root) / name
            if path.is_file() and not path.is_symlink():
                yield path


def remote_index(s3) -> dict:
    """Map each key under the prefix to (size, last_modified timestamp)."""
    index = {}
    paginator = s3.get_paginator("list_objects_v2")
    for page in paginator.paginate(Bucket=B2_BUCKET_NAME, Prefix=REMOTE_DEST_PREFIX):
        for obj in page.get("Contents", []):
            index[obj["Key"]] = (obj["Size"], obj["LastModified"].timestamp())
    return index


def backup_files(s3) -> tuple[int, int, int]:
    """Upload new and changed files. Returns (uploaded, unchanged, failed)."""
    index = remote_index(s3) if s3 else {}
    log.info(f"{len(index)} files already in the bucket under {REMOTE_DEST_PREFIX}")

    uploaded = unchanged = failed = 0
    uploaded_bytes = 0
    for path in local_files():
        key = REMOTE_DEST_PREFIX + path.relative_to(LOCAL_SOURCE_DIR).as_posix()
        try:
            stat = path.stat()
        except OSError as e:
            log.error(f"Can't read {path}: {e}")
            failed += 1
            continue

        remote = index.get(key)
        # Same size and uploaded after the file last changed: nothing to do.
        if remote and remote[0] == stat.st_size and remote[1] >= stat.st_mtime:
            unchanged += 1
            continue

        if DRY_RUN:
            log.info(f"[dry run] would upload {path} ({stat.st_size} bytes)")
            uploaded += 1
            uploaded_bytes += stat.st_size
            continue

        try:
            s3.upload_file(Filename=str(path), Bucket=B2_BUCKET_NAME, Key=key)
            uploaded += 1
            uploaded_bytes += stat.st_size
            log.info(f"Uploaded {key}")
            if UPLOAD_DELAY_SECONDS > 0:
                time.sleep(UPLOAD_DELAY_SECONDS)
        except (ClientError, BotoCoreError, OSError) as e:
            log.error(f"Failed to upload {path}: {e}")
            failed += 1

    log.info(f"Upload size: {uploaded_bytes / 1_048_576:.1f} MiB")
    return uploaded, unchanged, failed


def main() -> int:
    started = datetime.now(timezone.utc)
    log.info(
        f"--- Backup started{' (dry run)' if DRY_RUN else ''}: {LOCAL_SOURCE_DIR} -> "
        f"s3://{B2_BUCKET_NAME}/{REMOTE_DEST_PREFIX} ---"
    )

    if not LOCAL_SOURCE_DIR.is_dir():
        log.error(f"Source directory not found: {LOCAL_SOURCE_DIR}")
        return 1

    try:
        s3 = None if DRY_RUN and not B2_KEY_ID else create_s3_client()
        if s3:
            s3.head_bucket(Bucket=B2_BUCKET_NAME)  # fail fast on bad keys or bucket name
    except (EnvironmentError, ClientError, BotoCoreError) as e:
        log.error(f"Can't reach the bucket: {e}")
        return 1

    dump_failures = dump_databases()
    uploaded, unchanged, failed = backup_files(s3)

    took = (datetime.now(timezone.utc) - started).total_seconds()
    log.info(
        f"--- Backup finished in {took:.0f}s: {uploaded} uploaded, {unchanged} unchanged, "
        f"{failed} failed, {dump_failures} database dump(s) failed ---"
    )
    return 1 if failed or dump_failures else 0


if __name__ == "__main__":
    sys.exit(main())
