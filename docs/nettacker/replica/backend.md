# Backend Checklist: Nettacker Rebuilt

- [x] Secrets only in env vars (`.env.example` created)
- [x] Input validation on the server (FastAPI Pydantic models)
- [x] Authorisation checked on every read and write (User ID scoping on scans)
- [x] Rate limits on API routes
- [x] Webhook / streaming log signature verification
- [x] Uploads / target verification (IP/domain validation against SSRF/internal network risks)
- [x] No user data in URLs or logs
- [x] Dependencies audited
- [x] Privacy policy and terms placeholders ready
