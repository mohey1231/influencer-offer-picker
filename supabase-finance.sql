-- Campaign finance page (finance.html) — a SEPARATE platform for now (2026-12-11, testing phase).
-- Own accounts: fin_accounts, logins <username>@fin.picker.local. Influencer accounts (<username>@users.picker.local) cannot open it,
-- and finance accounts cannot open the influencer page. Own data: fin_docs. It reads and writes no influencer table.
-- Safe to re-run. Deletes nothing except the old shared-account access list fin_users (it only linked the two platforms).

-- ---------- accounts ----------
create table if not exists public.fin_accounts(
  username text primary key check (username ~ '^[a-z0-9][a-z0-9._-]{2,29}$'),
  email text generated always as (username || '@fin.picker.local') stored unique,
  role text not null default 'member' check (role in ('admin','member')),
  added_at timestamptz not null default now(),
  added_by text
);
alter table public.fin_accounts enable row level security;

create or replace function public.is_fin() returns boolean
language sql stable security definer set search_path = public as $$
  select exists(select 1 from public.fin_accounts where email = lower(auth.jwt()->>'email'));
$$;
create or replace function public.is_fin_admin() returns boolean
language sql stable security definer set search_path = public as $$
  select exists(select 1 from public.fin_accounts where email = lower(auth.jwt()->>'email') and role = 'admin');
$$;
grant execute on function public.is_fin() to authenticated;
grant execute on function public.is_fin_admin() to authenticated;

drop policy if exists "fin acc read" on public.fin_accounts;
drop policy if exists "fin acc insert" on public.fin_accounts;
drop policy if exists "fin acc update" on public.fin_accounts;
create policy "fin acc read" on public.fin_accounts for select to authenticated using (email = lower(auth.jwt()->>'email') or public.is_fin_admin());
create policy "fin acc insert" on public.fin_accounts for insert to authenticated with check (public.is_fin_admin());
create policy "fin acc update" on public.fin_accounts for update to authenticated using (public.is_fin_admin()) with check (public.is_fin_admin());
grant select, insert, update on public.fin_accounts to authenticated;
revoke delete on public.fin_accounts from authenticated, anon;   -- removing = fin_remove_user()

-- the old link to the influencer accounts
drop table if exists public.fin_users;

-- a login may be created only for a listed account of its own platform (same function as in supabase-setup.sql)
create or replace function public.only_listed_signup() returns trigger
language plpgsql security definer set search_path = public as $$
begin
  if lower(new.email) like '%@fin.picker.local' then
    if not exists(select 1 from public.fin_accounts where email = lower(new.email)) then raise exception 'USER_NOT_ALLOWED'; end if;
  elsif not exists(select 1 from public.app_users where email = lower(new.email)) then
    raise exception 'USER_NOT_ALLOWED';
  end if;
  return new;
end $$;

-- removing a finance account also removes its login (finance logins only)
create or replace function public.fin_drop_login() returns trigger
language plpgsql security definer set search_path = public, auth as $$
begin
  delete from auth.users where lower(email) = old.email;
  return old;
end $$;
drop trigger if exists fin_drop_login on public.fin_accounts;
create trigger fin_drop_login after delete on public.fin_accounts for each row execute function public.fin_drop_login();

create or replace function public.fin_remove_user(target text) returns void
language plpgsql security definer set search_path = public as $$
declare me text := (select username from public.fin_accounts where email = lower(auth.jwt()->>'email'));
begin
  if not public.is_fin_admin() then raise exception 'NOT_ADMIN'; end if;
  if lower(target) = me then raise exception 'NOT_SELF'; end if;
  delete from public.fin_accounts where username = lower(target);
  if not found then raise exception 'NO_USER'; end if;
end $$;

-- rollback of a failed add: only a row just made that has no login
create or replace function public.fin_undo_new_user(target text) returns void
language plpgsql security definer set search_path = public, auth as $$
begin
  if not public.is_fin_admin() then raise exception 'NOT_ADMIN'; end if;
  delete from public.fin_accounts a where a.username = lower(target) and a.added_at > now() - interval '15 minutes'
     and not exists (select 1 from auth.users u where lower(u.email) = a.email);
end $$;

create or replace function public.fin_set_password(target text, new_password text) returns void
language plpgsql security definer set search_path = public, auth, extensions as $$
begin
  if not public.is_fin_admin() then raise exception 'NOT_ADMIN'; end if;
  if length(new_password) < 8 then raise exception 'PASSWORD_TOO_SHORT'; end if;
  update auth.users set encrypted_password = extensions.crypt(new_password, extensions.gen_salt('bf')), updated_at = now()
   where lower(email) = (select email from public.fin_accounts where username = lower(target));
  if not found then raise exception 'NO_LOGIN'; end if;
end $$;

-- true until the first finance admin has a login (the page shows a one-time setup form)
create or replace function public.fin_needs_setup() returns boolean
language sql stable security definer set search_path = public, auth as $$
  select not exists(select 1 from auth.users u join public.fin_accounts a on a.email = lower(u.email) where a.role = 'admin');
$$;

revoke execute on function public.fin_remove_user(text) from public, anon;
revoke execute on function public.fin_undo_new_user(text) from public, anon;
revoke execute on function public.fin_set_password(text, text) from public, anon;
grant execute on function public.fin_remove_user(text) to authenticated;
grant execute on function public.fin_undo_new_user(text) to authenticated;
grant execute on function public.fin_set_password(text, text) to authenticated;
grant execute on function public.fin_needs_setup() to anon, authenticated;

insert into public.fin_accounts(username, role, added_by) values ('admin', 'admin', 'setup') on conflict (username) do nothing;

-- ---------- data ----------
create table if not exists public.fin_docs(
  collection text not null check (collection in ('camps','banks','months','settings')),
  id text not null,
  data jsonb not null,
  updated_at timestamptz not null default now(),
  updated_by text,
  primary key (collection, id)
);
alter table public.fin_docs enable row level security;
drop policy if exists "fin docs read" on public.fin_docs;
drop policy if exists "fin docs insert" on public.fin_docs;
drop policy if exists "fin docs update" on public.fin_docs;
drop policy if exists "fin docs delete" on public.fin_docs;
create policy "fin docs read" on public.fin_docs for select to authenticated using (public.is_fin());
create policy "fin docs insert" on public.fin_docs for insert to authenticated with check (public.is_fin());
create policy "fin docs update" on public.fin_docs for update to authenticated using (public.is_fin()) with check (public.is_fin());
create policy "fin docs delete" on public.fin_docs for delete to authenticated using (public.is_fin());
grant select, insert, update, delete on public.fin_docs to authenticated;

do $$ begin
  alter publication supabase_realtime add table public.fin_docs;
exception when duplicate_object then null; end $$;
