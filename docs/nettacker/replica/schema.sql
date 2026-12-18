-- Nettacker Rebuilt Database Schema

create table users (
  id uuid primary key default gen_random_uuid(),
  email text not null unique,
  password_hash text not null,
  role text not null default 'user' check (role in ('admin', 'user')),
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now()
);

create table scans (
  id uuid primary key default gen_random_uuid(),
  user_id uuid not null references users(id) on delete cascade,
  target text not null,
  status text not null default 'queued' check (status in ('queued', 'running', 'completed', 'failed', 'cancelled')),
  modules jsonb not null default '[]',
  options jsonb not null default '{}',
  started_at timestamptz,
  finished_at timestamptz,
  created_at timestamptz not null default now()
);
create index on scans (user_id, status);
create index on scans (target);

create table findings (
  id uuid primary key default gen_random_uuid(),
  scan_id uuid not null references scans(id) on delete cascade,
  module_name text not null,
  severity text not null default 'info' check (severity in ('high', 'medium', 'low', 'info')),
  description text not null,
  reference text,
  details jsonb not null default '{}',
  created_at timestamptz not null default now()
);
create index on findings (scan_id, severity);

create table scan_logs (
  id uuid primary key default gen_random_uuid(),
  scan_id uuid not null references scans(id) on delete cascade,
  level text not null default 'info' check (level in ('debug', 'info', 'warning', 'error', 'critical')),
  message text not null,
  timestamp timestamptz not null default now()
);
create index on scan_logs (scan_id, timestamp);
