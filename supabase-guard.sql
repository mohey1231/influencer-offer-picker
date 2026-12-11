-- Guard: no page can delete a person from app_users directly any more.
-- Removing a person = admin_remove_user(), called only by the influencer page's users panel.
-- admin_undo_new_user() only removes a row that was just added and has no login yet (rollback of a failed add).
-- Why: on 2026-12-10 the finance page's «حذف» button deleted shared users (and, through drop_login_on_remove, their logins).
-- Safe to re-run. Deletes nothing.

drop policy if exists "admin delete" on public.app_users;
revoke delete on public.app_users from authenticated, anon;

create or replace function public.admin_remove_user(target text) returns void
language plpgsql security definer set search_path = public as $$
declare me text := (select username from public.app_users where email = lower(auth.jwt()->>'email'));
begin
  if not public.is_admin() then raise exception 'NOT_ADMIN'; end if;
  if lower(target) = me then raise exception 'NOT_SELF'; end if;
  delete from public.app_users where username = lower(target);
  if not found then raise exception 'NO_USER'; end if;
end $$;
revoke execute on function public.admin_remove_user(text) from public, anon;
grant execute on function public.admin_remove_user(text) to authenticated;

create or replace function public.admin_undo_new_user(target text) returns void
language plpgsql security definer set search_path = public, auth as $$
begin
  if not public.is_admin() then raise exception 'NOT_ADMIN'; end if;
  delete from public.app_users a
   where a.username = lower(target)
     and a.added_at > now() - interval '15 minutes'
     and not exists (select 1 from auth.users u where lower(u.email) = a.email);
end $$;
revoke execute on function public.admin_undo_new_user(text) from public, anon;
grant execute on function public.admin_undo_new_user(text) to authenticated;
