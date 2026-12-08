-- Client approval link (approve.html): anyone with a campaign's approval link can ADD an answer to it.
-- Nothing else: anon cannot read, change or delete any row. The app only counts answers whose key
-- matches the campaign's current link key, so an answer without the link is ignored.
-- Run after supabase-data.sql. Safe to re-run.

drop policy if exists "public approval insert" on public.docs;
create policy "public approval insert" on public.docs for insert to anon
with check (
  collection = 'campaigns'
  and id ~ '^a[a-z0-9]{6,30}$'
  and data->>'kind' = 'approval'
  and data->>'via' = 'link'
  and coalesce(data->>'campId', '') <> ''
  and coalesce(data->>'key', '') ~ '^[a-z0-9]{8,20}$'
  and updated_by is null
  and length(data::text) < 60000
);
grant insert on public.docs to anon;
