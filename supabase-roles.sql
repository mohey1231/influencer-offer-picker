-- Influencer offer picker: three roles instead of two (2026-12-12).
--   admin  = المدير: everything, and manages the users
--   member = فريق المؤثرين: edits campaigns, the influencer list, files and approval links (what every member could do before)
--   viewer = عضو: sees the campaigns and sends campaign requests; cannot edit or delete anything, and cannot read bank details or files
-- Nobody's access changes by running this: everyone already listed stays admin or member until an admin picks another role.
-- Run after supabase-data.sql, supabase-approvals-internal.sql and supabase-files.sql. Safe to re-run. Deletes no data.

alter table public.app_users drop constraint if exists app_users_role_check;
alter table public.app_users add constraint app_users_role_check check (role in ('admin','member','viewer'));

create or replace function public.can_edit() returns boolean
language sql stable security definer set search_path = public as $$
  select exists(select 1 from public.app_users where email = lower(auth.jwt()->>'email') and role in ('admin','member'));
$$;

-- shared data
drop policy if exists "members read" on public.docs;
drop policy if exists "members insert" on public.docs;
drop policy if exists "members update" on public.docs;
drop policy if exists "members delete" on public.docs;
drop policy if exists "viewer request insert" on public.docs;
create policy "members read" on public.docs for select to authenticated
  using (public.can_edit() or (public.is_member() and not (collection = 'settings' and id like 'bank|%')));
create policy "members insert" on public.docs for insert to authenticated with check (public.can_edit());
create policy "members update" on public.docs for update to authenticated using (public.can_edit()) with check (public.can_edit());
create policy "members delete" on public.docs for delete to authenticated using (public.can_edit());
-- a viewer can only ADD a fresh campaign request
create policy "viewer request insert" on public.docs for insert to authenticated
with check (
  public.is_member()
  and collection = 'campaigns'
  and data->>'kind' = 'request'
  and data->>'status' = 'new'
  and coalesce(data->>'campId', '') = ''
  and length(data::text) < 8000
);

-- approval links
drop policy if exists "members all" on public.approval_links;
create policy "members all" on public.approval_links for all to authenticated using (public.can_edit()) with check (public.can_edit());

create or replace function public.appr_create(p_id text, p_camp text, p_key text, p_pin text, p_offer jsonb, p_scope text default 'client')
returns void language plpgsql security definer set search_path = public, extensions as $$
begin
  if not public.can_edit() then raise exception 'not allowed' using errcode = '42501'; end if;
  if coalesce(p_pin, '') !~ '^[0-9]{4,8}$' then raise exception 'pin must be 4-8 digits'; end if;
  if coalesce(p_scope, '') not in ('client','internal') then raise exception 'bad scope'; end if;
  if length(p_offer::text) > 300000 then raise exception 'offer too large'; end if;
  -- one live link per campaign and scope: a new link cancels the old one of the same scope only
  delete from public.approval_links where camp_id = p_camp and scope = p_scope;
  insert into public.approval_links(id, camp_id, key, pin_hash, offer, created_by, scope)
  values (p_id, p_camp, p_key, crypt(p_pin, gen_salt('bf')), p_offer, lower(auth.jwt()->>'email'), p_scope);
end $$;
revoke all on function public.appr_create(text, text, text, text, jsonb, text) from public, anon;
grant execute on function public.appr_create(text, text, text, text, jsonb, text) to authenticated;

-- price quotes and receipts
drop policy if exists "inf files read" on storage.objects;
drop policy if exists "inf files insert" on storage.objects;
drop policy if exists "inf files delete" on storage.objects;
create policy "inf files read" on storage.objects for select to authenticated
  using (bucket_id = 'inf-files' and public.can_edit());
create policy "inf files insert" on storage.objects for insert to authenticated
  with check (bucket_id = 'inf-files' and public.can_edit());
create policy "inf files delete" on storage.objects for delete to authenticated
  using (bucket_id = 'inf-files' and public.can_edit());
