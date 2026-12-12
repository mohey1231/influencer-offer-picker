-- Influencer offer picker: price quotes and receipts (files) per campaign.
-- A private storage bucket; only signed-in members of the influencer platform can read, add or delete.
-- Safe to re-run. Nothing here touches existing tables or data.

insert into storage.buckets (id, name, public, file_size_limit, allowed_mime_types)
values ('inf-files', 'inf-files', false, 10485760, array['image/*','application/pdf'])
on conflict (id) do update set public = false, file_size_limit = excluded.file_size_limit, allowed_mime_types = excluded.allowed_mime_types;

drop policy if exists "inf files read" on storage.objects;
drop policy if exists "inf files insert" on storage.objects;
drop policy if exists "inf files delete" on storage.objects;
create policy "inf files read" on storage.objects for select to authenticated
  using (bucket_id = 'inf-files' and public.is_member());
create policy "inf files insert" on storage.objects for insert to authenticated
  with check (bucket_id = 'inf-files' and public.is_member());
create policy "inf files delete" on storage.objects for delete to authenticated
  using (bucket_id = 'inf-files' and public.is_member());
