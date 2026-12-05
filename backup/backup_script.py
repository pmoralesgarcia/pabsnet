import os
import logging
import boto3
from botocore.exceptions import ClientError
from pathlib import Path
import time

# --- Configuration ---
# Credentials and endpoint are pulled from environment variables
B2_KEY_ID = os.environ.get("B2_KEY_ID")
B2_APP_KEY = os.environ.get("B2_APP_KEY")
B2_BUCKET_NAME = os.environ.get("B2_BUCKET_NAME")
B2_ENDPOINT_URL = os.environ.get("B2_ENDPOINT_URL") # Pulled from docker-compose.yml
# Local directory inside the container (mounted from host)
LOCAL_SOURCE_DIR = Path("/backup/data")
# Remote path prefix (the "specific location" in the bucket)
REMOTE_DEST_PREFIX = os.environ.get("REMOTE_DEST_PREFIX", "daily_backup/")

# Delay in seconds to pause after each file upload (0 for no delay)
UPLOAD_DELAY_SECONDS = float(os.environ.get("UPLOAD_DELAY_SECONDS", 0))

# --- Setup Logging ---
logging.basicConfig(
    level=logging.INFO,
    format='%(asctime)s - %(levelname)s - %(message)s'
)

def create_s3_client():
    """Initializes and returns the B2 S3 client."""
    if not all([B2_KEY_ID, B2_APP_KEY, B2_BUCKET_NAME, B2_ENDPOINT_URL]):
        logging.error("Missing required environment variables (B2 credentials or B2_ENDPOINT_URL).")
        raise EnvironmentError("Missing Backblaze S3 credentials/endpoint.")

    try:
        s3_client = boto3.client(
            's3',
            endpoint_url=B2_ENDPOINT_URL,
            aws_access_key_id=B2_KEY_ID,
            aws_secret_access_key=B2_APP_KEY,
            # B2 often ignores region, but we supply a dummy one for boto3 compatibility
            region_name="us-west-004" 
        )
        return s3_client
    except Exception as e:
        logging.error(f"Error creating S3 client: {e}")
        raise

def backup_directory():
    """
    Walks a local directory and uploads files to the B2 bucket, throttling 
    the process using time.sleep() if UPLOAD_DELAY_SECONDS > 0.
    """
    logging.info(f"Starting backup from {LOCAL_SOURCE_DIR} to bucket '{B2_BUCKET_NAME}' at prefix '{REMOTE_DEST_PREFIX}'")
    logging.info(f"Throttle set: {UPLOAD_DELAY_SECONDS} seconds delay per file.")

    if not LOCAL_SOURCE_DIR.is_dir():
        logging.error(f"Local source directory not found: {LOCAL_SOURCE_DIR}")
        return

    try:
        s3_client = create_s3_client()
    except EnvironmentError:
        return # Exit if credentials are bad
    
    uploaded_count = 0
    
    # Walk through the local directory recursively
    for path in LOCAL_SOURCE_DIR.rglob("*"):
        if path.is_file():
            # Construct the S3 key, maintaining directory structure
            relative_path = path.relative_to(LOCAL_SOURCE_DIR)
            s3_key = REMOTE_DEST_PREFIX + str(relative_path).replace("\\", "/") # Use forward slashes

            try:
                # boto3 automatically checks file metadata (ETag/size/timestamp) 
                # before re-uploading, ensuring only changed files are sent.
                logging.info(f"Checking/Uploading {path} to s3://{B2_BUCKET_NAME}/{s3_key}")
                
                s3_client.upload_file(
                    Filename=str(path), 
                    Bucket=B2_BUCKET_NAME, 
                    Key=s3_key
                )
                
                uploaded_count += 1
                
                # Apply the throttling delay if set
                if UPLOAD_DELAY_SECONDS > 0:
                    time.sleep(UPLOAD_DELAY_SECONDS) 

            except ClientError as e:
                logging.error(f"Failed to upload {path}. Error: {e}")
            except Exception as e:
                logging.error(f"An unexpected error occurred during upload: {e}")

    logging.info(f"--- Backup Complete ---")
    logging.info(f"Processed files: {uploaded_count}")

if __name__ == "__main__":
    backup_directory()
