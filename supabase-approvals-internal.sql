-- Internal approval (management) next to the client approval, 2026-12-11.
-- Each campaign can have one live link per scope: 'client' (prices only) and 'internal' (cost, official price, profit, margin).
-- A new link replaces only the old link of the SAME scope. Answers carry the scope.
-- Run after supabase-approvals-v2.sql. Safe to re-run. Existing client links keep working (scope defaults to 'client').

alter table public.approval_links add column if not exists scope text not null default 'client';
do $$ begin
  alter table public.approval_links add constraint approval_links_scope_chk check (scope in ('client','internal'));
exception when duplicate_object then null; end $$;

-- the old 5-argument version would clash with the new one (same call, two candidates)
drop function if exists public.appr_create(text, text, text, text, jsonb);

create or replace function public.appr_create(p_id text, p_camp text, p_key text, p_pin text, p_offer jsonb, p_scope text default 'client')
returns void language plpgsql security definer set search_path = public, extensions as $$
begin
  if not public.is_member() then raise exception 'not allowed' using errcode = '42501'; end if;
  if coalesce(p_pin, '') !~ '^[0-9]{4,8}$' then raise exception 'pin must be 4-8 digits'; end if;
  if coalesce(p_scope, '') not in ('client','internal') then raise exception 'bad scope'; end if;
  if length(p_offer::text) > 300000 then raise exception 'offer too large'; end if;
  -- one live link per campaign and scope: a new link cancels the old one of the same scope only
  delete from public.approval_links where camp_id = p_camp and scope = p_scope;
  insert into public.approval_links(id, camp_id, key, pin_hash, offer, created_by, scope)
  values (p_id, p_camp, p_key, crypt(p_pin, gen_salt('bf')), p_offer, lower(auth.jwt()->>'email'), p_scope);
end $$;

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
  return jsonb_build_object('offer', r.offer, 'scope', r.scope);
end $$;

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
    jsonb_build_object('kind', 'approval', 'via', 'pin', 'scope', r.scope, 'campId', r.camp_id, 'key', r.key, 'link', r.id,
      'campName', left(coalesce(r.offer->>'n', ''), 120), 'by', left(coalesce(p_by, ''), 80), 'notes', left(coalesce(p_notes, ''), 600),
      'decisions', p_decisions, 'ids', ids, 'product', coalesce(r.offer->>'p', ''),
      'createdAt', (extract(epoch from clock_timestamp()) * 1000)::bigint));
  return jsonb_build_object('ok', true);
end $$;

revoke all on function public.appr_create(text, text, text, text, jsonb, text) from public, anon;
grant execute on function public.appr_create(text, text, text, text, jsonb, text) to authenticated;
grant execute on function public.appr_open(text, text) to anon, authenticated;
grant execute on function public.appr_submit(text, text, text, text, jsonb) to anon, authenticated;
