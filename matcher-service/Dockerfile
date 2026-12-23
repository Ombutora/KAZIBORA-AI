FROM python:3.10-slim

WORKDIR /srv

# Install system dependencies
RUN apt-get update && apt-get install -y gcc \
    && rm -rf /var/lib/apt/lists/*

COPY requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt

# The service code is the `app` package: /srv/app
COPY app/ ./app/

# docker-compose.yml overrides the command for the Celery worker
CMD ["uvicorn", "app.main:app", "--host", "0.0.0.0", "--port", "8001"]
