# KaziBora AI Platform

KaziBora AI lets employers post jobs, upload candidate CVs and get the candidates ranked against each job, with a score card that explains each ranking. Employers pay for a subscription with M-Pesa.

The platform is a set of services run together with Docker Compose. Clients talk only to **platform-core**; the other services are internal.

## Services

| Service | Folder | Stack | Port | Role |
|---|---|---|---|---|
| `platform-core` | `platform-core/` | Laravel 12, PHP | 9000 | The public API: accounts (JWT), jobs, CV uploads, rankings, M-Pesa payments and subscriptions. Owns the database schema (migrations). |
| `platform-worker` | `platform-core/` | Laravel queue worker | none | Runs the background jobs: text extraction and parsing of each CV, then scoring. |
| `nlp-service` | `nlp-service/` | FastAPI, spaCy | 8000 | Turns CV text into structured data: name, contacts, skills, education, experience. Flags Kenyan institutions using the `kenyan_institutions` table. |
| `matcher-api` | `matcher-service/` | FastAPI | 8001 | Accepts scoring requests and queues them in Celery. |
| `matcher-worker` | `matcher-service/` | Celery, sentence-transformers | none | Scores candidates against a job: semantic similarity plus skills, experience and education signals. |
| `redis` | | Redis 7 | 6379 | Queue for the Laravel jobs, and broker and result store for Celery. |
| `db` | | MariaDB 10.6 | 3306 | The database. |

## How a CV becomes a ranking

1. The employer uploads a CV (PDF or DOCX) to `POST /api/candidates/upload`, optionally with a `job_id`.
2. `platform-worker` extracts the text and sends it to `nlp-service` (`POST /parse`).
3. The parsed skills, education and experience are stored with the candidate.
4. If a job was given, or the employer calls `POST /api/jobs/{id}/score-all`, the candidate is sent to the matcher, and the score is stored in `match_scores`.
5. `GET /api/jobs/{id}/candidates` returns the employer's candidates ranked by score, with the breakdown.

## Running it

You need Docker with Docker Compose.

1. Copy the settings file and fill it in:
   ```bash
   cp platform-core/.env.example platform-core/.env
   ```
   For payments, set `MPESA_CONSUMER_KEY`, `MPESA_CONSUMER_SECRET`, `MPESA_PASSKEY`, `MPESA_SHORTCODE`, `MPESA_CALLBACK_URL` (the base URL, without the token) and `MPESA_CALLBACK_TOKEN`. The comments in `.env.example` explain each one. Without them the API still runs, and payment requests answer 503.

2. Start everything from the project root:
   ```bash
   docker compose up --build -d
   ```
   `platform-core` runs the database migrations on startup. They create every table and fill in the list of Kenyan institutions.

3. Check that it is up:
   ```bash
   ./test_system.sh        # or: .\test_system.ps1 on Windows
   ```
   - Platform API: http://localhost:9000/api/health
   - NLP service docs: http://localhost:8000/docs
   - Matcher docs: http://localhost:8001/docs

## API overview

Everything is under `http://localhost:9000/api`. Send the token from register or login as `Authorization: Bearer <token>`.

| Area | Routes | Access |
|---|---|---|
| Health | `GET /health` | Public |
| Auth | `POST /auth/register`, `POST /auth/login`, `GET /auth/me` | Public, except `/me` |
| Plans and payments | `GET /payments/plans`; `POST /payments/initiate`, `GET /payments/status/{checkoutRequestId}`, `GET /payments/history`, `GET /payments/subscription` | Plans are public; the rest need login |
| Jobs | `GET/POST /jobs`, `GET/PUT/DELETE /jobs/{id}`, `GET /jobs/{id}/candidates`, `POST /jobs/{id}/score-all` | Login and an active subscription |
| Candidates | `GET /candidates`, `POST /candidates/upload`, `POST /candidates/upload-bulk`, `GET /candidates/{id}` | Login and an active subscription |

Without an active subscription, jobs and candidates answer `402` with a link to the plans. Employers see only their own jobs and candidates.

M-Pesa payments use STK Push. Safaricom calls `POST /payments/mpesa/callback/{MPESA_CALLBACK_TOKEN}`, and the payment is confirmed with an STK query before the subscription starts.

## Database

The Laravel migrations in `platform-core/database/migrations/` are the only schema. To change a table, add a migration. Don't edit the database by hand.

## Development notes

- The local settings in `docker-compose.yml` (`root`/`root` database login, `APP_KEY`, `JWT_SECRET`) are for development only. Change them before deploying.
- `nlp-service` and `matcher-service` publish their ports for local testing. They have no authentication, so don't expose them publicly.
