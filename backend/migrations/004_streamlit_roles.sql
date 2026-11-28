-- Streamlit supports these seven role labels through its server-side email
-- allowlists. Expo's separate public.users role constraint remains unchanged.
-- Apply once to existing Supabase projects after the base schema.
ALTER TABLE public.auth_accounts
    DROP CONSTRAINT IF EXISTS auth_accounts_role_check;

ALTER TABLE public.auth_accounts
    DROP CONSTRAINT IF EXISTS auth_accounts_role_allowed_check;

ALTER TABLE public.auth_accounts
    ADD CONSTRAINT auth_accounts_role_allowed_check
    CHECK (role IN ('viewer', 'inputer', 'agronomist', 'auditor', 'admin', 'administrator', 'manager'));
