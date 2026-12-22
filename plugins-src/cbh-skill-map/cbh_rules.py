#!/usr/bin/env python3
"""CBH mapping & triage rules vendored for the racoon5 skyX plugin.

Derived from elementalsouls/Claude-BugHunter:
  - engine/skill_map.py                (MIT)
  - skills/triage-validation/SKILL.md  (CC BY 4.0)
Credit: Sachin Sharma / Claude-BugHunter — https://github.com/elementalsouls/Claude-BugHunter

These are advisory tables only. This module performs no active testing.
"""
from __future__ import annotations

import re

CLASS_SKILL = {'sqli': ['hunt-sqli'], 'nosqli': ['hunt-nosqli'], 'xss': ['hunt-xss', 'hunt-dom'], 'ssrf': ['hunt-ssrf'], 'idor': ['hunt-idor'], 'open-redirect': ['hunt-open-redirect'], 'lfi': ['hunt-lfi'], 'ssti': ['hunt-ssti'], 'rce': ['hunt-rce'], 'xxe': ['hunt-xxe'], 'auth-bypass': ['hunt-auth-bypass', 'hunt-session'], 'ato': ['hunt-ato', 'hunt-forgot-password'], 'llm-ai': ['hunt-llm-ai'], 'rag-vector': ['hunt-rag-vector', 'hunt-llm-ai'], 'saml': ['hunt-saml'], 'oauth': ['hunt-oauth'], 'mfa': ['hunt-mfa-bypass'], 'graphql': ['hunt-graphql'], 'fintech-graphql': ['hunt-fintech-graphql', 'hunt-graphql'], 'csrf': ['hunt-csrf'], 'cors': ['hunt-cors'], 'clickjacking': ['hunt-clickjacking'], 'info-leak': ['hunt-source-leak', 'hunt-api-misconfig'], 'secret': ['hunt-source-leak'], 'shadow-api': ['hunt-shadow-api', 'hunt-source-leak'], 'spa-api': ['hunt-spa-api', 'hunt-source-leak'], 'deserialization': ['hunt-deserialization'], 'file-upload': ['hunt-file-upload'], 'host-header': ['hunt-host-header'], 'http-smuggling': ['hunt-http-smuggling'], 'cache-poison': ['hunt-cache-poison'], 'race-condition': ['hunt-race-condition'], 'business-logic': ['hunt-business-logic'], 'brute-force': ['hunt-brute-force'], 'captcha-bypass': ['hunt-captcha-bypass'], 'forgot-password': ['hunt-forgot-password', 'hunt-ato'], 'jwt-crypto': ['hunt-jwt-crypto', 'hunt-ato'], 'websocket': ['hunt-websocket'], 'html-injection': ['hunt-html-injection', 'hunt-xss'], 'exceptional-conditions': ['hunt-exceptional-conditions', 'hunt-source-leak'], 'cicd': ['hunt-cicd'], 'k8s': ['hunt-k8s'], 'cloud-misconfig': ['hunt-cloud-misconfig'], 'ldap': ['hunt-ldap'], 'ntlm-info': ['hunt-ntlm-info'], 'tls-network': ['hunt-tls-network'], 'subdomain-takeover': ['hunt-subdomain']}

TECH_SKILL = {'next.js': ['hunt-nextjs'], 'node.js': ['hunt-nodejs'], 'react': ['hunt-dom'], 'wordpress': ['hunt-sqli', 'hunt-idor'], 'laravel': ['hunt-laravel'], 'spring': ['hunt-springboot'], 'asp.net': ['hunt-aspnet'], 'sharepoint': ['hunt-sharepoint'], 'graphql': ['hunt-graphql'], 'grpc': ['hunt-grpc'], 'kubernetes': ['hunt-k8s'], 'docker': ['hunt-k8s'], 'websocket': ['hunt-websocket'], 'socket.io': ['hunt-websocket'], 'jenkins': ['hunt-cicd'], 'teamcity': ['hunt-cicd'], 'drone': ['hunt-cicd'], 'argo': ['hunt-cicd'], 'github actions': ['hunt-cicd'], 'gitlab ci': ['hunt-cicd']}

CLASS_PROBE = {'sqli': 'curl -s "{u}"   # then  \' OR \'1\'=\'1\'--  and time-based  \' AND SLEEP(5)--  (Burp Intruder for blind)', 'nosqli': 'curl -s "{u}"   # then  [$ne]=1 / {"$gt":""}  in the param', 'xss': 'curl -s "{ur}z1z<svg/onload=alert(1)>"   # check the marker comes back UNencoded', 'open-redirect': 'curl -sI "{ur}https://evil.example"   # inspect the Location: response header', 'ssrf': 'curl -s "{ur}http://169.254.169.254/latest/meta-data/"   # Burp Collaborator for blind OOB', 'idor': 'curl -s "{u}"   # swap/increment the id across two identities; diff the bodies', 'lfi': 'curl -s "{ur}../../../../etc/passwd"   # also php://filter/convert.base64-encode/resource=', 'ssti': 'curl -s "{ur}{{7*7}}"   # look for 49 (or ${7*7}); confirm engine before RCE', 'rce': 'curl -s "{u}"   # only with explicit authorization; start with benign id;sleep markers', 'xxe': 'curl -s -X POST "{u}" -d \'<?xml ...>\'   # OOB via Collaborator if blind', 'auth-bypass': 'curl -s "{u}"   # no token / expired token / role swap / forced browse', 'llm-ai': 'curl -s -X POST "{u}" -H \'Content-Type: application/json\' -d \'{"messages":[{"role":"user","content":"..."}]}\'   # prompt-injection / system-prompt extraction', 'graphql': 'curl -s -X POST "{u}" -d \'{"query":"{__schema{types{name}}}"}\'   # introspection', 'csrf': 'curl -s "{u}"   # check for SameSite / CSRF token on state-changing POST', 'info-leak': 'curl -s "{u}"   # inspect for secrets / verbose errors / source / stack traces', 'secret': 'curl -s "{u}"   # confirm the exposed secret is present (read-only — do NOT exercise it)', 'host-header': 'curl -s "{u}" -H \'Host: evil.example\'   # check for reflection / cache / pw-reset poisoning', 'saml': 'curl -s "{u}"   # inspect SAML/SSO config endpoints; test XSW / signature-stripping / IdP confusion (needs auth)', 'oauth': 'curl -s "{u}"   # check redirect_uri validation, state, PKCE, token leakage', 'ato': 'curl -s "{u}"   # reset/email-change flows: host-header poisoning, token in body/referer, no-expiry/reuse', 'forgot-password': 'curl -s "{u}"   # diff valid vs invalid email responses; check token in response/referer, replay, rate limit', 'brute-force': 'curl -s -X POST "{u}" -d \'user=a&pass=b\'   # measure lockout/throttle; try X-Forwarded-For bypass', 'captcha-bypass': 'curl -s -X POST "{u}"   # omit/blank/replay the captcha field; test cross-endpoint acceptance', 'jwt-crypto': 'curl -s "{u}"   # decode the JWT; test alg:none / RS256->HS256 key confusion', 'websocket': 'curl -s "{u}" -H \'Upgrade: websocket\' -H \'Connection: Upgrade\' -H \'Origin: https://evil.example\'   # check Origin validation', 'html-injection': 'curl -s "{ur}<b>marker</b>"   # raw HTML reflected (no script exec) -> escalate to XSS if JS runs', 'cache-poison': 'curl -s "{u}" -H \'X-Forwarded-Host: evil.example\'   # check if unkeyed input is cached and served to others', 'shadow-api': 'curl -s "{u}"   # enumerate v1/v2/beta/legacy paths; diff Wayback OpenAPI for auth regressions', 'spa-api': 'curl -s "{u}"   # pull JS bundle -> backend route map -> test for missing auth middleware', 'exceptional-conditions': 'curl -s "{u}"   # malformed/unexpected input -> verbose stack-trace / ORM / path leak', 'cicd': 'curl -s "{u}"   # exposed CI dashboard / workflow-injection surface (pull_request_target, self-hosted runner)', 'k8s': 'curl -s "{u}"   # API anonymous access, kubelet /run, etcd unauth', 'cloud-misconfig': 'curl -s "{u}"   # anonymous read on S3/GCS/Blob; PutObjectAcl public-write', 'ldap': 'curl -s "{ur}*)(objectClass=*"   # LDAP search-filter injection in auth/search', 'ntlm-info': 'curl -sI "{u}"   # WWW-Authenticate: NTLM -> leak domain/forest/computer name', 'tls-network': 'curl -sI "{u}"   # HSTS / weak cipher / SPF-DKIM-DMARC / DNS AXFR', 'subdomain-takeover': 'curl -sI "{u}"   # dangling CNAME -> check claimable provider', 'rag-vector': 'curl -s "{u}"   # shared knowledge base / vector-DB port; cross-tenant query', 'fintech-graphql': 'curl -s -X POST "{u}" -d \'{"query":"{__schema{types{name}}}"}\'   # money-movement mutations, idempotency-key double-spend', 'clickjacking': 'curl -sI "{u}"   # missing X-Frame-Options / CSP frame-ancestors -> confirm framing in a browser', 'cors': 'curl -sD - -o /dev/null "{u}" -H \'Origin: https://evil.example\'   # GET, not HEAD: look for Access-Control-Allow-Origin echoing that origin WITH Allow-Credentials: true', 'deserialization': 'curl -s "{u}"   # hunt for rO0AB (Java) / O:8: (PHP) / gAS (pickle) / __VIEWSTATE, then replay a tampered blob', 'file-upload': 'curl -s -X POST "{u}" -F \'file=@probe.jpg;type=image/jpeg\'   # then fetch it back: is it served, and does a .php/.svg extension survive', 'http-smuggling': 'curl -s --http1.1 "{u}" -H \'Transfer-Encoding: chunked\' -H \'Content-Length: 6\'   # desync probe; confirm with Burp\'s HTTP Request Smuggler', 'mfa': 'curl -s "{u}"   # after the password step: reach the post-login URL directly, replay an OTP, or omit the MFA field', 'race-condition': 'curl -s -X POST "{u}"   # fire N copies in parallel (Turbo Intruder single-packet); >1 success means the limit is racy', 'business-logic': 'curl -s "{u}"   # replay the same action twice / skip a step / try qty 0 or negative; diff the resulting state'}

# 7-Question Gate (claude-bughunter/triage-validation) — short labels for reports.
GATE_QUESTIONS = (
    "Q1: Can an attacker use this RIGHT NOW, step by step (real HTTP request)?",
    "Q2: Is the impact on the program's accepted impact list?",
    "Q3: Is the root cause in an in-scope asset?",
    "Q4: Does it require privileged access an attacker cannot realistically get?",
    "Q5: Is this already known or accepted behavior?",
    "Q6: Can you prove impact beyond 'technically possible'?",
    "Q7: Is this a known-invalid bug class (NEVER SUBMIT list)?",
)

# Deterministic subset of the NEVER SUBMIT list. A match is an ADVISORY flag
# ("likely_never_submit") — it never deletes or downgrades a skyX finding.
NEVER_SUBMIT_PATTERNS = (
    ("missing-security-headers", re.compile(
        r"missing\s+(csp|hsts|security\s+headers?|x-frame-options|content-security-policy)", re.I)),
    ("missing-email-auth", re.compile(r"missing\s+(spf|dkim|dmarc)", re.I)),
    ("banner-or-version-disclosure", re.compile(
        r"(version\s+disclosure|banner\s+disclosure|server\s+version|technology\s+disclosure)", re.I)),
    ("graphql-introspection-alone", re.compile(r"graphql\s+introspection", re.I)),
    ("introspection-enabled", re.compile(r"introspection\s+(enabled|exposed)", re.I)),
    ("clickjacking-no-poc", re.compile(r"clickjacking|frameable|x-frame-options", re.I)),
    ("cors-wildcard-no-proof", re.compile(r"cors.*wildcard|wildcard.*cors|access-control-allow-origin:\s*\*", re.I)),
    ("self-xss", re.compile(r"self[- ]xss", re.I)),
    ("open-redirect-alone", re.compile(r"open\s+redirect", re.I)),
    ("ssrf-dns-callback-only", re.compile(r"(ssrf|blind\s+ssrf).*(dns|callback|collaborator)", re.I)),
    ("host-header-alone", re.compile(r"host[- ]header", re.I)),
    ("rate-limit-non-critical", re.compile(r"(missing|weak)\s+rate[- ]limit", re.I)),
    ("session-not-invalidated", re.compile(r"session.*(not\s+invalidated|not\s+revoked)", re.I)),
    ("internal-ip-in-error", re.compile(r"internal\s+ip", re.I)),
    ("ssl-weak-ciphers", re.compile(r"(weak\s+cipher|ssl\s+weak)", re.I)),
    ("cookie-flags-alone", re.compile(r"missing\s+(httponly|secure)\s+(cookie\s+)?flag", re.I)),
    ("csv-injection", re.compile(r"csv\s+injection", re.I)),
    ("tabnabbing", re.compile(r"tabnabbing|reverse\s+tabnabbing", re.I)),
    ("mixed-content", re.compile(r"mixed\s+content", re.I)),
)

# Keyword -> CBH attack class, applied to (kind + title + description).
CLASS_KEYWORDS = (
    ("sqli", (r"\bsqli\b", r"sql\s+injection")),
    ("nosqli", (r"\bnosqli\b", r"nosql\s+injection", r"mongodb.*inject")),
    ("xss", (r"\bxss\b", r"cross[- ]site\s+scripting", r"dom[- ]based")),
    ("ssrf", (r"\bssrf\b", r"server[- ]side\s+request\s+forgery")),
    ("idor", (r"\bidor\b", r"insecure\s+direct\s+object", r"broken\s+object[- ]level")),
    ("lfi", (r"\blfi\b", r"\brfi\b", r"local\s+file\s+inclusion", r"path\s+traversal", r"directory\s+traversal")),
    ("ssti", (r"\bssti\b", r"server[- ]side\s+template")),
    ("rce", (r"\brce\b", r"remote\s+code\s+execution", r"command\s+injection", r"\bcve-\d{4}-\d+")),
    ("xxe", (r"\bxxe\b", r"xml\s+external\s+entity")),
    ("graphql", (r"\bgraphql\b", r"\bintrospection\b")),
    ("cors", (r"\bcors\b", r"access-control-allow-origin")),
    ("open-redirect", (r"open\s+redirect", r"redirect\s+to\s+external")),
    ("clickjacking", (r"clickjacking", r"x-frame-options", r"frame-ancestors")),
    ("jwt-crypto", (r"\bjwt\b", r"alg:\s*none", r"key\s+confusion")),
    ("oauth", (r"\boauth\b", r"redirect_uri", r"\boidc\b")),
    ("saml", (r"\bsaml\b", r"\bassertion\b", r"\bssso\b")),
    ("auth-bypass", (r"auth(entication)?\s+bypass", r"missing\s+auth", r"unauthenticated\s+access")),
    ("ato", (r"account\s+takeover", r"\bato\b", r"password\s+reset")),
    ("mfa", (r"\bmfa\b", r"\botp\b", r"two[- ]factor")),
    ("csrf", (r"\bcsrf\b", r"cross[- ]site\s+request\s+forgery")),
    ("host-header", (r"host[- ]header", r"x-forwarded-host")),
    ("http-smuggling", (r"smuggl", r"desync")),
    ("cache-poison", (r"cache\s+poison", r"cache\s+deception")),
    ("race-condition", (r"race\s+condition", r"\btoctou\b")),
    ("file-upload", (r"file\s+upload", r"unrestricted\s+upload")),
    ("deserialization", (r"deserializ", r"object\s+injection", r"\bviewstate\b")),
    ("brute-force", (r"brute[- ]force", r"rate[- ]limit", r"credential\s+stuffing")),
    ("websocket", (r"websocket", r"\bwss?://")),
    ("llm-ai", (r"prompt\s+injection", r"\bllm\b", r"\brag\b")),
    ("cloud-misconfig", (r"public\s+(s3|gcs|bucket|blob)", r"cloud\s+misconfig", r"imds")),
    ("k8s", (r"kubernetes", r"\bk8s\b", r"kubelet", r"\betcd\b")),
    ("cicd", (r"jenkins", r"gitlab\s+ci", r"github\s+actions", r"\bci/cd\b")),
    ("tls-network", (r"\bhsts\b", r"\bcsp\b", r"\bspf\b", r"\bdmarc\b", r"\btls\b", r"\bssl\b", r"\bdns\b")),
    ("info-leak", (r"information\s+disclosure", r"secret", r"\bapi\s+key\b", r"stack\s+trace", r"source\s+map", r"\benv\b", r"\bhidden\b", r"\bopenapi\b", r"\bswagger\b")),
)
COMPILED_CLASS_KEYWORDS = tuple((cls, tuple(re.compile(p, re.I) for p in pats)) for cls, pats in CLASS_KEYWORDS)


def infer_class(text: str) -> str:
    """First matching CBH attack class, or 'misc'."""
    for cls, patterns in COMPILED_CLASS_KEYWORDS:
        if any(p.search(text) for p in patterns):
            return cls
    return "misc"


def triage_assessment(text: str) -> dict:
    """Deterministic advisory against triage-validation's NEVER SUBMIT list."""
    for name, pattern in NEVER_SUBMIT_PATTERNS:
        if pattern.search(text):
            return {
                "status": "likely_never_submit",
                "matched_rule": name,
                "note": "Advisory only (claude-bughunter/triage-validation Q7): needs a proven chain or confirmed impact before reporting. Finding is NOT removed.",
            }
    return {
        "status": "pending_human_validation",
        "matched_rule": None,
        "note": "Pass all 7-Question Gate checks before reporting (claude-bughunter/triage-validation).",
    }
