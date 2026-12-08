FROM python:3.11-slim

ENV TZ=America/Los_Angeles
RUN ln -snf /usr/share/zoneinfo/$TZ /etc/localtime && echo $TZ > /etc/timezone

# cron runs the schedule; the clients dump MariaDB and Postgres.
RUN apt-get update && \
    apt-get install -y --no-install-recommends cron mariadb-client postgresql-client && \
    rm -rf /var/lib/apt/lists/*

RUN pip install --no-cache-dir boto3

WORKDIR /app
COPY backup_script.py entrypoint.sh /app/
RUN chmod +x /app/entrypoint.sh

ENTRYPOINT ["/app/entrypoint.sh"]
