-- Public campaign-request form (request.html): anyone with the link can ADD a new campaign request.
-- Nothing else: anon cannot read, change or delete any row, and the request must look like a fresh one.
-- Run after supabase-data.sql. Safe to re-run.

drop policy if exists "public request insert" on public.docs;
create policy "public request insert" on public.docs for insert to anon
with check (
  collection = 'campaigns'
  and id ~ '^r[a-z0-9]{6,30}$'
  and data->>'kind' = 'request'
  and data->>'via' = 'form'
  and data->>'status' = 'new'
  and coalesce(data->>'campId', '') = ''
  and updated_by is null
  and length(data::text) < 4000
);
grant insert on public.docs to anon;
