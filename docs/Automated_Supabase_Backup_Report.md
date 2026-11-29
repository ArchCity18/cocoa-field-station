# Automated Supabase Backup Report

**Project:** Cocoa Field Station
**Purpose:** Document the scheduled database backup, security controls, verification evidence, and recovery steps.
**Report date:** 29 November 2026

## Summary

Cocoa Field Station now has a GitHub Actions workflow that exports the Supabase application schema every day at **09:00 UTC**. The workflow encrypts the export before storing it as a GitHub Actions artifact. Artifacts are retained for **30 days**.

A manual verification run completed successfully on **28 November 2026**. The workflow was later updated to the 09:00 UTC schedule. The first scheduled run after that change should be checked separately in GitHub Actions.

## Design and operation

The workflow is defined in [`../.github/workflows/supabase-backup.yml`](../.github/workflows/supabase-backup.yml). It runs on a GitHub-hosted Ubuntu runner and follows these steps:

1. It checks that the `SUPABASE_DB_URL` and `BACKUP_ENCRYPTION_KEY` repository secrets are configured.
2. It normalizes the database URL and connects to Supabase with PostgreSQL TLS required.
3. It selects a PostgreSQL client compatible with the server version.
4. It uses `pg_dump` to export the `public` schema in PostgreSQL custom archive format.
5. It checks the archive with `pg_restore --list`.
6. It encrypts the archive using OpenSSL AES-256-CBC with PBKDF2 and SHA-256, then decrypts a temporary copy and checks it again.
7. It removes the temporary working directory and uploads the encrypted archive as a GitHub Actions artifact.

The workflow can also be started manually from the repository’s **Actions** tab using **Supabase database backup** → **Run workflow**.

## Scope

The export contains the Supabase `public` schema, including application tables and their data in that schema. It does not include Supabase-managed internal schemas, Supabase Storage objects, repository secrets, source code, or a separate XAMPP, MySQL, or SQLite database. If the PHP API or another component still stores data in a different database, that database needs its own backup workflow.

## Security controls

| Control | Implementation | Purpose |
|---|---|---|
| Secret storage | Database URL and encryption key are GitHub repository Actions secrets. Values are not printed in workflow logs. | Keeps credentials out of source control and normal logs. |
| TLS in transit | `PGSSLMODE=require` for the PostgreSQL connection. | Protects the connection between the runner and Supabase. |
| Artifact encryption | OpenSSL AES-256-CBC, PBKDF2, SHA-256; key is provided through a secret. | Protects downloaded artifacts without the encryption key. |
| Archive checks | `pg_restore --list` runs before encryption and after decryption. | Detects missing or unreadable archives before upload. |
| Temporary files | Restrictive `umask`; temporary plaintext working directory is removed after encryption. | Limits exposure of the dump on the short-lived runner. |
| Retention | GitHub artifact retention is 30 days. | Provides recent recovery points with a bounded retention period. |

GitHub will not reveal the value of an existing secret after it is saved. Keep the original `BACKUP_ENCRYPTION_KEY` in a separate, approved password manager or secure store. **If that key is lost, existing encrypted artifacts cannot be decrypted.** Never put the key in this report, a committed file, or a screenshot.

## Verification evidence

| Evidence | Result |
|---|---|
| Workflow run | [Run 46105975620](https://github.com/ArchCity18/cocoa-field-station/actions/runs/46105975620) |
| Trigger and time | Manual run, 28 November 2026 at 04:06 UTC |
| Status | Success; export, encryption, archive validation, and artifact upload completed |
| Artifact | `cocoa-field-station-supabase-backup-46105975620` |
| Artifact size | 28.7 KB (29,414 bytes) |
| Expiry | 28 December 2026 at approximately 04:06 UTC |
| Daily schedule | 09:00 UTC, set in commit `299750e` |

![Screenshot of the GitHub Actions repository secrets page; only secret names are visible.](backup-report-assets/github-actions-backup-secrets.png)

*Figure 1. Repository Actions secrets page. Secret values are not displayed.*

![Close-up of the two backup secret names shown in GitHub.](backup-report-assets/github-actions-backup-secret-names.png)

*Figure 2. Close-up of the configured secret names. This is a crop of Figure 1.*

## Find and download a backup

1. Open the [Cocoa Field Station GitHub repository](https://github.com/ArchCity18/cocoa-field-station) and select **Actions**.
2. Choose **Supabase database backup** and open a run with a green **Success** status.
3. Scroll to **Artifacts** and download the item named `cocoa-field-station-supabase-backup-<run-id>`.
4. Extract the downloaded ZIP. The `.dump.enc` file inside is encrypted. The artifact expires after 30 days.

## Restore guidance

Restore to a separate test database first. A restore can create or replace database objects; do not use the production database as the first restore target. Supply the key through the `BACKUP_ENCRYPTION_KEY` environment variable rather than typing it into a shared script or report.

Decrypt the archive, then confirm it is readable:

```sh
openssl enc -d -aes-256-cbc -pbkdf2 -md sha256 \
  -in cocoa-field-station-<timestamp>.dump.enc \
  -out cocoa-field-station.dump \
  -pass env:BACKUP_ENCRYPTION_KEY

pg_restore --list cocoa-field-station.dump
```

After confirming the target is a non-production test database, restore with a securely supplied connection URI:

```sh
pg_restore --no-owner --no-acl \
  --dbname="$RESTORE_DATABASE_URL" \
  cocoa-field-station.dump
```

Check the restored tables and representative row counts, then open the application against the test database and verify its main data views. Record the result and any errors as a restore test.

## Limitations and follow-up

- A daily schedule gives approximately 24-hour recovery points when every run succeeds. A failed run extends that gap, so check the **Actions** page for failed runs and confirm an artifact was uploaded.
- The 30-day GitHub artifact is short-term storage, not an independent disaster-recovery location. Consider keeping an additional encrypted copy in separately controlled cloud storage or on an offline drive.
- Perform and document a restore test before relying on the workflow as a proven recovery plan.
- If app data remains in another database, add and monitor a separate backup for that database.

## Implementation references

- [Backup workflow source](../.github/workflows/supabase-backup.yml)
- [Successful verification run](https://github.com/ArchCity18/cocoa-field-station/actions/runs/46105975620)
- Schedule update: commit `299750e` on `main`
