-- Client approval link, v2: a SHORT link (approve.html#<id>) that opens only with a PIN.
-- The offer is stored here, not inside the link. The PIN is stored hashed (bcrypt).
-- The client page can only call appr_open / appr_submit with the link id + PIN; it cannot read any table.
-- 10 wrong PINs lock the link (the team makes a new one from the campaign).
-- Run after supabase-data.sql. Safe to re-run. Replaces supabase-approvals.sql (old long links stop accepting answers).

create extension if not exists pgcrypto with schema extensions;

create table if not exists public.approval_links(
  id text primary key check (id ~ '^[a-z0-9]{6,12}$'),
  camp_id text not null,
  key text not null,
  pin_hash text not null,
  offer jsonb not null,
  fails int not null default 0,
  created_at timestamptz not null default now(),
  created_by text
);
alter table public.approval_links enable row level security;
drop policy if exists "members all" on public.approval_links;
create policy "members all" on public.approval_links for all to authenticated using (public.is_member()) with check (public.is_member());
grant select, insert, update, delete on public.approval_links to authenticated;
revoke all on public.approval_links from anon;

-- team: make a link (the PIN is hashed here, never stored in plain text)
create or replace function public.appr_create(p_id text, p_camp text, p_key text, p_pin text, p_offer jsonb)
returns void language plpgsql security definer set search_path = public, extensions as $$
begin
  if not public.is_member() then raise exception 'not allowed' using errcode = '42501'; end if;
  if coalesce(p_pin, '') !~ '^[0-9]{4,8}$' then raise exception 'pin must be 4-8 digits'; end if;
  if length(p_offer::text) > 300000 then raise exception 'offer too large'; end if;
  -- one live link per campaign: a new link cancels the old one
  delete from public.approval_links where camp_id = p_camp;
  insert into public.approval_links(id, camp_id, key, pin_hash, offer, created_by)
  values (p_id, p_camp, p_key, crypt(p_pin, gen_salt('bf')), p_offer, lower(auth.jwt()->>'email'));
end $$;

-- client: open the offer with the PIN
create or replace function public.appr_open(p_id text, p_pin text)
returns jsonb language plpgsql security definer set search_path = public, extensions as $$
declare r public.approval_links;
begin
  select * into r from public.approval_links where id = p_id;
  if not found then return jsonb_build_object('err', 'missing'); end if;
  if r.fails >= 10 then return jsonb_build_object('err', 'locked'); end if;
  if r.pin_hash <> crypt(coalesce(p_pin, ''), r.pin_hash) then
    update public.approval_links set fails = fails + 1 where id = p_id;
    return jsonb_build_object('err', 'pin', 'left', greatest(0, 9 - r.fails));
  end if;
  if r.fails > 0 then update public.approval_links set fails = 0 where id = p_id; end if;
  return jsonb_build_object('offer', r.offer);
end $$;

-- client: send the answer (checked again with the PIN; campaign id and key come from the link, not from the browser)
create or replace function public.appr_submit(p_id text, p_pin text, p_by text, p_notes text, p_decisions jsonb)
returns jsonb language plpgsql security definer set search_path = public, extensions as $$
declare r public.approval_links; ids jsonb;
begin
  select * into r from public.approval_links where id = p_id;
  if not found then return jsonb_build_object('err', 'missing'); end if;
  if r.fails >= 10 then return jsonb_build_object('err', 'locked'); end if;
  if r.pin_hash <> crypt(coalesce(p_pin, ''), r.pin_hash) then
    update public.approval_links set fails = fails + 1 where id = p_id;
    return jsonb_build_object('err', 'pin', 'left', greatest(0, 9 - r.fails));
  end if;
  if jsonb_typeof(p_decisions) <> 'object' or length(p_decisions::text) > 60000 then return jsonb_build_object('err', 'bad'); end if;
  select coalesce(jsonb_agg(x->0), '[]'::jsonb) into ids from jsonb_array_elements(r.offer->'it') x;
  insert into public.docs(collection, id, data) values ('campaigns',
    'a' || substr(md5(random()::text || clock_timestamp()::text), 1, 14),
    jsonb_build_object('kind', 'approval', 'via', 'pin', 'campId', r.camp_id, 'key', r.key, 'link', r.id,
      'campName', left(coalesce(r.offer->>'n', ''), 120), 'by', left(coalesce(p_by, ''), 80), 'notes', left(coalesce(p_notes, ''), 600),
      'decisions', p_decisions, 'ids', ids, 'product', coalesce(r.offer->>'p', ''),
      'createdAt', (extract(epoch from clock_timestamp()) * 1000)::bigint));
  return jsonb_build_object('ok', true);
end $$;

revoke all on function public.appr_create(text, text, text, text, jsonb) from public, anon;
grant execute on function public.appr_create(text, text, text, text, jsonb) to authenticated;
grant execute on function public.appr_open(text, text) to anon, authenticated;
grant execute on function public.appr_submit(text, text, text, text, jsonb) to anon, authenticated;

-- the old open link (offer inside the URL, no PIN) may no longer add answers
drop policy if exists "public approval insert" on public.docs;
