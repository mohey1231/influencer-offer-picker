-- Campaign finance page (finance.html): its own data table and its own access list.
-- Uses the same logins as the influencer page (app_users), but only usernames listed in fin_users
-- can open the finance data. The influencer page's members cannot read fin_docs.
-- Run after supabase-setup.sql and supabase-data.sql. Safe to re-run. Adds tables only; changes nothing that exists.

create table if not exists public.fin_users(
  username text primary key references public.app_users(username) on delete cascade,
  added_at timestamptz not null default now(),
  added_by text
);
alter table public.fin_users enable row level security;

create or replace function public.is_fin() returns boolean
language sql stable security definer set search_path = public as $$
  select exists(select 1 from public.fin_users f join public.app_users a on a.username = f.username
                where a.email = lower(auth.jwt()->>'email'));
$$;
grant execute on function public.is_fin() to authenticated;

-- finance users see the list; an influencer-page admin can also manage it (to add the first people)
drop policy if exists "fin read" on public.fin_users;
drop policy if exists "fin add" on public.fin_users;
drop policy if exists "fin remove" on public.fin_users;
create policy "fin read" on public.fin_users for select to authenticated using (public.is_fin() or public.is_admin()
  or username = (select username from public.app_users where email = lower(auth.jwt()->>'email')));
create policy "fin add" on public.fin_users for insert to authenticated with check (public.is_fin() or public.is_admin());
create policy "fin remove" on public.fin_users for delete to authenticated using (public.is_fin() or public.is_admin());
grant select, insert, delete on public.fin_users to authenticated;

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

-- first finance user: the admin account (add Emad and others from the page's «الصلاحيات» tab)
insert into public.fin_users(username, added_by) values ('admin', 'setup') on conflict do nothing;
