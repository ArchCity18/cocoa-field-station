"""Interactive field-station interface for the simulated cocoa decision demo."""
import json
import hashlib
import hmac
from pathlib import Path
import time
from datetime import date

import pandas as pd
import streamlit as st

import db
import totp
from agent import create_and_log_recommendation
from data.seed import PLOTS, generate_seed_data


ROOT = Path(__file__).parent
LOGO = ROOT / "assets" / "cocoa-field-station-logo.svg"
HERO = ROOT / "assets" / "cocoa-tree-golden-hero.jpg"
BACKUP_SECRETS_SCREENSHOT = ROOT / "docs" / "backup-report-assets" / "github-actions-backup-secrets.png"
BACKUP_SECRETS_DETAIL = ROOT / "docs" / "backup-report-assets" / "github-actions-backup-secret-names.png"

st.set_page_config(
    page_title="Cocoa Field Station",
    page_icon=":material/eco:",
    layout="wide",
    initial_sidebar_state="expanded",
)

db.init_db()
db.seed_weather(generate_seed_data())
st.session_state.setdefault("started", False)
st.session_state.setdefault("current_recommendation", None)
st.session_state.setdefault("selected_plot", "Plot A")
st.session_state.setdefault("workspace_view", "Plot monitor")

ACTION_ICONS = {
    "spray": ":material/water_drop:",
    "wait": ":material/hourglass_empty:",
    "inspect": ":material/search:",
}


def show_home():
    """Welcome growers with cocoa-specific language and a distinct visual identity."""
    st.badge("A COCOA GROWER'S FIELD DESK", icon=":material/eco:", color="green")
    hero_left, hero_right = st.columns([1.05, 0.95], vertical_alignment="center", gap="large")
    with hero_left:
        st.title("Know your cocoa fields. Tend them with confidence.")
        st.write(
            "A thoughtful view of changing conditions across your cocoa plots, "
            "with practical next steps you can review before you act."
        )
        preview_plot = st.selectbox("Start with a plot", list(PLOTS), key="home_plot")
        preview = pd.DataFrame(db.weather_for_plot(preview_plot, limit=7))
        if not preview.empty:
            metrics = st.columns(3)
            metrics[0].metric("Rain this week", f"{preview['rainfall_mm'].sum():.1f} mm", border=True)
            metrics[1].metric("Average humidity", f"{preview['humidity_pct'].mean():.0f}%", border=True)
            metrics[2].metric("Field notes", f"{len(preview)} days", border=True)
        if st.button("Explore the field station", type="primary", icon=":material/arrow_forward:"):
            st.session_state.started = True
            st.session_state.selected_plot = preview_plot
            st.rerun()
    with hero_right:
        st.image(str(HERO), width="stretch", caption="Cocoa pods in golden plantation light")
    st.space("medium")
    st.subheader("A field routine built around your judgement")
    steps = st.columns(3)
    for col, icon, heading, detail in zip(
        steps,
        (":material/water_drop:", ":material/visibility:", ":material/how_to_reg:"),
        ("Read the conditions", "See why it matters", "Make the call"),
        (
            "Bring recent rainfall, humidity, and temperature into view.",
            "Review the evidence and confidence behind each suggestion.",
            "Approve the suggestion or record your own decision and reason.",
        ),
    ):
        with col.container(border=True):
            st.markdown(icon)
            st.markdown(f"**{heading}**")
            st.caption(detail)
    st.caption("DEMO NOTE · All weather is simulated. Agronomy thresholds are unverified placeholders, not farm advice.")


def show_authentication():
    """Render a focused Google sign-in screen matching the Expo client."""
    try:
        auth_config = st.secrets.get("auth", {})
    except (FileNotFoundError, st.errors.StreamlitSecretNotFoundError):
        auth_config = {}
    google_config = auth_config.get("google") if hasattr(auth_config, "get") else None

    auth_mode = st.session_state.get("auth_mode", "Sign in")
    outer_left, auth_panel, outer_right = st.columns([0.55, 1.8, 0.55], vertical_alignment="top")
    with auth_panel:
        brand_icon, brand_name = st.columns([0.18, 0.82], vertical_alignment="center")
        with brand_icon:
            if LOGO.exists():
                st.image(str(LOGO), width=48)
        with brand_name:
            st.markdown("**Cocoa Field Station**")
            st.caption("IDENTITY & FIELD ACCESS")

        st.space("small")
        st.badge("SECURE SIGN-IN", icon=":material/verified_user:", color="green")
        st.title("Welcome back." if auth_mode == "Sign in" else "Join your field station.")
        st.write(
            "Sign in with Google to continue to your cocoa workspace."
            if auth_mode == "Sign in"
            else "Create your field station account with Google. It only takes a moment."
        )
        auth_mode = st.segmented_control(
            "Choose an account option", ["Sign in", "Create account"],
            default="Sign in", key="auth_mode",
        )

        sign_in_col, privacy_col = st.columns([1.15, 0.85], gap="medium", vertical_alignment="top")
        with sign_in_col:
            with st.container(border=True):
                st.subheader("Continue with Google", icon=":material/account_circle:")
                st.write("Your password stays with Google. This app never asks for it.")
                if google_config:
                    if st.button("Continue with Google", type="primary", icon=":material/login:", width="stretch"):
                        st.login("google")
                else:
                    st.info(
                        "Google sign-in is not configured yet. Add OAuth details to `.streamlit/secrets.toml`; setup steps are in the README.",
                        icon=":material/settings:",
                    )
                st.caption("First sign-in connects Google Authenticator. Future sign-ins need a current six-digit code.")
        with privacy_col:
            with st.container(border=True):
                st.subheader("Private by design", icon=":material/lock:")
                st.write("Google verifies your identity. The app stores no Google password.")
                st.caption("Authenticator secrets are encrypted in the app database. Field records remain shared in this prototype. Live AI receives weather metrics and decision labels, not notes or account emails.")

        if st.button("Back to welcome page", icon=":material/arrow_back:"):
            st.session_state.started = False
            st.rerun()


def clear_mfa_state():
    for key in ("mfa_subject", "mfa_verified_sub", "mfa_verified_at", "mfa_pending_secret", "mfa_pending_sub", "mfa_started_at", "mfa_attempts", "auth_role"):
        st.session_state.pop(key, None)


def require_authenticator():
    """Gate protected Streamlit pages behind an enrolled TOTP factor."""
    identity = st.user
    sub = str(identity.get("sub", "")).strip()
    email = str(identity.get("email", "")).strip().lower()
    name = str(identity.get("name", "")).strip() or email
    if not sub or not email:
        st.error("Google did not provide a verified account identity. Sign out and try again.")
        if st.button("Sign out", key="mfa_identity_signout"):
            clear_mfa_state()
            st.logout()
        return False

    if st.session_state.get("mfa_subject") != sub:
        clear_mfa_state()
        st.session_state.mfa_subject = sub
        st.session_state.mfa_started_at = time.time()
        st.session_state.mfa_attempts = 0

    if st.session_state.get("mfa_verified_sub") == sub:
        verified_at = st.session_state.get("mfa_verified_at", 0)
        if time.time() - verified_at <= 12 * 60 * 60:
            account = db.auth_account(sub)
            if not account:
                st.error("This account has been removed from the field station.")
                if st.button("Sign out", key="disabled_account_signout"):
                    clear_mfa_state()
                    st.logout()
                return False
            st.session_state.auth_role = account["role"]
            return True
        # Require a fresh authenticator check at least every 12 hours.
        st.session_state.pop("mfa_verified_sub", None)
        st.session_state.pop("mfa_verified_at", None)
        st.session_state.mfa_started_at = time.time()
        st.session_state.mfa_attempts = 0

    auth_config = st.secrets.get("auth", {})
    cookie_secret = str(auth_config.get("cookie_secret", ""))
    if len(cookie_secret) < 32:
        st.error("Authenticator storage is not configured. Add a long random cookie_secret under [auth] in Streamlit Secrets.")
        return False

    def email_set(value):
        if isinstance(value, str):
            # Support comma or space separated
            value = value.replace(" ", ",")
            value = value.split(",")
            return {str(item).strip().lower() for item in value if str(item).strip()}
        if isinstance(value, (list, tuple, set)):
            return {str(item).strip().lower() for item in value if str(item).strip()}
        return set()

    bootstrap_role = "inputer"
    if email in email_set(st.secrets.get("ADMINISTRATOR_EMAILS", [])):
        bootstrap_role = "administrator"
    elif email in email_set(st.secrets.get("ADMIN_EMAILS", [])):
        bootstrap_role = "admin"
    elif email in email_set(st.secrets.get("MANAGER_EMAILS", [])):
        bootstrap_role = "manager"
    elif email in email_set(st.secrets.get("AGRONOMIST_EMAILS", [])):
        bootstrap_role = "agronomist"
    elif email in email_set(st.secrets.get("AUDITOR_EMAILS", [])):
        bootstrap_role = "auditor"
    elif email in email_set(st.secrets.get("VIEWER_EMAILS", [])):
        bootstrap_role = "viewer"
    account = db.get_or_create_auth_account(sub, email, name, bootstrap_role=bootstrap_role)
    if not account:
        st.error("This account has been removed from the field station. Contact a manager if access should be restored.")
        if st.button("Sign out", key="blocked_account_signout"):
            clear_mfa_state()
            st.logout()
        return False
    st.session_state.auth_role = account["role"]

    now = time.time()
    if now - st.session_state.mfa_started_at > 600:
        st.error("This authenticator challenge expired. Sign out and start again.")
        if st.button("Restart sign-in", key="mfa_expired_signout"):
            clear_mfa_state()
            st.logout()
        return False
    if st.session_state.mfa_attempts >= 5:
        st.error("Too many incorrect authenticator codes. Sign out and start again.")
        if st.button("Restart sign-in", key="mfa_locked_signout"):
            clear_mfa_state()
            st.logout()
        return False

    enrolled = bool(account.get("totp_secret_enc"))
    if enrolled:
        try:
            secret = totp.decrypt_secret(account["totp_secret_enc"], cookie_secret)
        except Exception:
            st.error("The saved authenticator key cannot be opened. Check that your Streamlit cookie_secret has not changed.")
            return False
    else:
        pending_sub = st.session_state.get("mfa_pending_sub")
        if pending_sub != sub or not st.session_state.get("mfa_pending_secret"):
            st.session_state.mfa_pending_sub = sub
            st.session_state.mfa_pending_secret = totp.new_secret()
        secret = st.session_state.mfa_pending_secret
    _, factor_card, _ = st.columns([0.55, 1.9, 0.55], vertical_alignment="top")
    with factor_card:
        brand_icon, brand_name = st.columns([0.18, 0.82], vertical_alignment="center")
        with brand_icon:
            if LOGO.exists():
                st.image(str(LOGO), width=48)
        with brand_name:
            st.markdown("**Cocoa Field Station**")
            st.caption("IDENTITY & FIELD ACCESS")

        with st.container(border=True):
            if enrolled:
                st.badge("STEP 2 OF 2 · VERIFY", icon=":material/verified_user:", color="green")
                st.title("Check your authenticator")
                st.write("Google sign-in is complete. Now confirm it’s you with the code from your authenticator app.")
                st.info(
                    "Open Google Authenticator and choose the **Cocoa Field Station** entry for this account. "
                    "Enter its current six-digit code; it refreshes every 30 seconds."
                )
            else:
                st.badge("STEP 2 OF 2 · SET UP", icon=":material/verified_user:", color="green")
                st.title("Connect Google Authenticator")
                st.write("Add this account to Google Authenticator. Scan the QR code, then enter the code shown in the app to finish setup.")
                qr_col, key_col = st.columns([1, 1], vertical_alignment="center")
                with qr_col:
                    st.image(totp.qr_image(totp.provisioning_uri(secret, email)), caption="Scan with Google Authenticator")
                with key_col:
                    st.markdown("**Manual setup key**")
                    st.code(secret, language=None)
                    st.warning("Keep this key private. Anyone who has it can generate sign-in codes for your account.")

            with st.form("authenticator-code-form"):
                code = st.text_input("Authenticator code", max_chars=6, placeholder="Enter 6 digits", autocomplete="one-time-code")
                submitted = st.form_submit_button("Verify and continue", type="primary", icon=":material/lock_open:", width="stretch")
            if submitted:
                if totp.verify_code(secret, code):
                    if not enrolled:
                        db.set_totp_secret(sub, totp.encrypt_secret(secret, cookie_secret))
                    db.record_successful_login("streamlit", sub, email)
                    st.session_state.mfa_verified_sub = sub
                    st.session_state.mfa_verified_at = time.time()
                    st.session_state.pop("mfa_pending_secret", None)
                    st.session_state.pop("mfa_pending_sub", None)
                    st.session_state.mfa_attempts = 0
                    st.rerun()
                st.session_state.mfa_attempts += 1
                st.error(f"That code is incorrect. Attempts remaining: {5 - st.session_state.mfa_attempts}.")
            st.caption(f"Google account: {email} · This verification expires after 10 minutes.")
            if enrolled:
                with st.expander("Can’t access your authenticator?"):
                    st.write(
                        "Restarting the app will not create a new QR code because this account already has an authenticator linked. "
                        "If you changed or lost your phone, contact a field-station administrator to reset this account’s authenticator enrollment. "
                        "After the reset is confirmed, sign out and sign in again to scan a new QR code."
                    )
            if st.button("Sign out", key="mfa_signout", icon=":material/logout:"):
                clear_mfa_state()
                st.logout()
    return False


def show_sidebar():
    with st.sidebar:
        if LOGO.exists():
            st.logo(str(LOGO), size="large")
        st.caption("COCOA FIELD STATION")
        st.markdown("### Your workspace")
        role = st.session_state.get("auth_role", "user")
        views = ["Plot monitor", "Decision journal", "Backup report"] + (["Account directory"] if role in {"manager", "admin", "administrator"} else [])
        if st.session_state.get("workspace_view") not in views:
            st.session_state.workspace_view = views[0]
        st.radio(
            "Workspace", views,
            key="workspace_view", label_visibility="collapsed",
            horizontal=False,
        )
        st.space("small")
        st.caption("ACCOUNT")
        name = st.user.get("name") or st.user.get("email") or "Signed in"
        st.caption(name)
        st.caption(f"ROLE · {st.session_state.get('auth_role', 'user').upper()}")
        if st.button("Sign out", icon=":material/logout:", width="stretch"):
            clear_mfa_state()
            st.logout()
        st.caption("SIMULATED DATA · NOT FARM ADVICE")


def show_backup_report():
    """Explain the scheduled database backup and provide evidence and recovery steps."""
    st.caption("SYSTEM OPERATIONS  /  DATA PROTECTION")
    st.title("Automated database backups", icon=":material/backup:")
    st.write(
        "Cocoa Field Station exports its Supabase application data each day. "
        "The backup is encrypted before it is stored in GitHub Actions."
    )

    summary = st.columns(3)
    summary[0].metric("Schedule", "09:00 UTC")
    summary[1].metric("Artifact retention", "30 days")
    summary[2].metric("Latest verified run", "Successful")

    with st.container(border=True):
        st.subheader("What the backup covers", icon=":material/database:")
        st.write(
            "The workflow exports the Supabase `public` schema, including the application's "
            "tables and records. It does not include Supabase Storage objects, GitHub secrets, "
            "application source files, or any separate XAMPP, MySQL, or SQLite database."
        )
        st.caption(
            "The successful verification run was manually triggered on 28 November 2026 at 04:06 UTC. "
            "The daily schedule was changed afterward; check Actions for the first scheduled run at 09:00 UTC."
        )

    st.subheader("Backup safeguards", icon=":material/verified_user:")
    safeguards = st.columns(2)
    with safeguards[0].container(border=True):
        st.markdown("**Credentials stay in GitHub secrets**")
        st.caption("`SUPABASE_DB_URL` and `BACKUP_ENCRYPTION_KEY` are not stored in the repository source.")
        st.markdown("**Encrypted database connection**")
        st.caption("The PostgreSQL connection requires TLS.")
    with safeguards[1].container(border=True):
        st.markdown("**Encrypted backup file**")
        st.caption("OpenSSL AES-256-CBC with PBKDF2 and SHA-256 protects the archive.")
        st.markdown("**Archive checked before upload**")
        st.caption("The workflow verifies the dump with `pg_restore --list`, including after decryption.")

    st.subheader("GitHub configuration", icon=":material/key:")
    if BACKUP_SECRETS_SCREENSHOT.exists():
        st.image(
            str(BACKUP_SECRETS_SCREENSHOT),
            width="stretch",
            caption="Repository Actions secrets. Only secret names are visible; values are never shown.",
            alt="GitHub repository Actions secrets list showing the backup key and database URL secret names",
        )
        if BACKUP_SECRETS_DETAIL.exists():
            with st.expander("View the backup secret names close-up"):
                st.image(
                    str(BACKUP_SECRETS_DETAIL),
                    width="stretch",
                    alt="Close-up of the repository backup secret names, with values hidden",
                )
    else:
        st.info("The configuration screenshot is not included in this deployment.")

    st.subheader("Find a backup artifact", icon=":material/folder_open:")
    st.markdown(
        "1. Open the [Cocoa Field Station repository](https://github.com/ArchCity18/cocoa-field-station).\n"
        "2. Select **Actions**, then **Supabase database backup**.\n"
        "3. Open a run marked **Success** and scroll to **Artifacts**.\n"
        "4. Download `cocoa-field-station-supabase-backup-<run-id>` and extract the ZIP.\n"
        "5. The `.dump.enc` file is encrypted and expires after 30 days."
    )
    st.link_button(
        "Open the latest verified backup run",
        "https://github.com/ArchCity18/cocoa-field-station/actions/runs/46105975620",
        icon=":material/open_in_new:",
    )

    with st.expander("Restore a downloaded backup"):
        st.warning(
            "Restore to a separate test database first. A restore can create or replace database objects. "
            "Do not use the production database as the first restore target."
        )
        st.write(
            "Keep the encryption key in a password manager or another protected secret store. "
            "GitHub will not reveal a saved secret again; if the key is lost, encrypted backups cannot be decrypted."
        )
        st.code(
            "openssl enc -d -aes-256-cbc -pbkdf2 -md sha256 "
            "-in cocoa-field-station-<timestamp>.dump.enc "
            "-out cocoa-field-station.dump -pass env:BACKUP_ENCRYPTION_KEY\n\n"
            "pg_restore --list cocoa-field-station.dump\n\n"
            "pg_restore --no-owner --no-acl "
            "--dbname=\"$RESTORE_DATABASE_URL\" cocoa-field-station.dump",
            language="bash",
        )
        st.caption("A restore test has not yet been recorded. Verify the restored tables and app views before relying on recovery.")

    st.caption(
        "Implementation: `.github/workflows/supabase-backup.yml` · "
        "schedule update: commit `299750e` · recovery artifacts are retained for 30 days."
    )


def show_account_directory():
    role = st.session_state.get("auth_role")
    if role not in {"manager", "admin", "administrator"}:
        st.error("Manager, admin, or administrator role required.")
        st.stop()
    st.caption("ROLE MANAGEMENT  /  ACCOUNTS")
    st.title("Account directory", icon=":material/manage_accounts:")
    st.write("Managers can add inputers. Admins can remove inputers. Administrators can do both.")
    can_add = role in {"manager", "administrator"}
    can_delete = role in {"admin", "administrator"}
    can_view_account_activity = role in {"admin", "administrator"}
    cookie_secret = str(st.secrets.get("auth", {}).get("cookie_secret", ""))
    if can_add:
        st.subheader("Add an inputer")
        with st.form("add_inputer_form", clear_on_submit=True):
            invite_name = st.text_input("Inputer name")
            invite_email = st.text_input("Google account email", placeholder="inputer@example.com")
            invited = st.form_submit_button("Add inputer", type="primary", icon=":material/person_add:")
        if invited:
            if len(invite_name.strip()) < 2 or "@" not in invite_email:
                st.error("Enter the inputer's name and a valid email address.")
            else:
                ok, message = db.create_inputer_invite(invite_email, invite_name, st.user.get("email", ""))
                (st.success if ok else st.error)(message)
    records = db.auth_accounts() if can_view_account_activity else []
    invites = db.inputer_invites()
    def account_label(identity):
        digest = hmac.new(cookie_secret.encode(), identity.encode(), hashlib.sha256).hexdigest()[:12]
        return f"CFS-{digest.upper()}"

    visible_records = [{
        "Account ID": account_label(row["google_sub"]),
        "Email": row["email"],
        "Name": row["name"],
        "Role": row["role"],
        "Created": row["created_at"],
        "Authenticator": row["authenticator"],
        "Successful logins": row["login_count"],
        "Last login (UTC)": row["last_login_at"] or "Never",
    } for row in records]
    if can_view_account_activity:
        st.subheader("Registered accounts")
        if visible_records:
            st.dataframe(
                pd.DataFrame(visible_records),
                hide_index=True,
                width="stretch",
                alt="Administrator account directory with role and successful sign-in summary",
            )
        else:
            st.info("No accounts have completed sign-in yet.")
        st.caption("Login counts include completed sign-ins after authenticator verification. Times are UTC. Account IDs are app-generated display identifiers; this system has no subscription or billing IDs.")
        with st.expander("Recent successful sign-ins"):
            events = db.recent_successful_logins("streamlit", 100)
            if events:
                event_rows = [{
                    "Account ID": account_label(row["account_id"]),
                    "Email": row["email"],
                    "Signed in (UTC)": row["logged_in_at"],
                } for row in events]
                st.dataframe(
                    pd.DataFrame(event_rows),
                    hide_index=True,
                    width="stretch",
                    alt="Recent successful authenticator-verified sign-ins",
                )
            else:
                st.caption("No completed sign-ins have been recorded yet.")
        with st.container(border=True):
            st.subheader("Password storage and key handling", icon=":material/encrypted:")
            st.markdown("**Hashing algorithm — Argon2id.** The PHP API verifies passwords using PHP's password hashing functions.")
            st.markdown("**Salt — unique per password.** PHP generates it automatically and includes it in the encoded password hash.")
            st.markdown("**Pepper — server-side secret.** It is held in private server configuration and combined with the password before hashing.")
            st.markdown("**Google sign-in.** Streamlit uses Google OIDC and stores no Google password. Expo Google-linked accounts have no user-chosen local password.")
            st.caption("For security, the dashboard never reveals password hashes, salt or pepper values, Google identity tokens, or authenticator secrets.")
    else:
        st.info("Registered account details and sign-in history are restricted to Admin and Administrator roles.")
    if invites:
        st.subheader("Pending inputer invitations")
        frame = pd.DataFrame(invites).rename(columns={"email": "Email", "name": "Name", "invited_by": "Added by", "created_at": "Created"})
        st.dataframe(frame, hide_index=True, width="stretch")
    if can_delete:
        targets = [(row["google_sub"], row["email"], row["name"], "registered account") for row in records if row["role"] == "inputer"]
        targets += [(None, row["email"], row["name"], "pending invitation") for row in invites]
        if targets:
            with st.form("delete_inputer_form"):
                target = st.selectbox("Inputer to remove", targets, format_func=lambda item: f"{item[2]} · {item[1]} ({item[3]})")
                confirmed = st.checkbox("I confirm this inputer's access should be removed")
                deleted = st.form_submit_button("Delete inputer", type="secondary", icon=":material/person_remove:")
            if deleted:
                if not confirmed:
                    st.error("Confirm the removal before continuing.")
                else:
                    done = (db.delete_inputer_account(target[0]) if target[0] else False) or db.delete_inputer_invite(target[1])
                    if done:
                        st.success(f"Removed inputer access for {target[1]}.")
                        st.rerun()
                    st.error("The selected inputer was not found or no longer has inputer access.")


def show_plot_picker():
    st.caption("FIELD JOURNAL  /  SELECT A PLOT")
    selected_plot = st.pills(
        "Choose a plot",
        options=list(PLOTS),
        selection_mode="single",
        key="selected_plot",
        label_visibility="collapsed",
        width="stretch",
    )
    selected_plot = selected_plot or list(PLOTS)[0]
    st.caption(PLOTS[selected_plot])


def show_plot_monitor(plot_id):
    role = st.session_state.get("auth_role", "viewer")
    can_review = role not in {"viewer", "auditor"}
    observations = db.weather_for_plot(plot_id)
    frame = pd.DataFrame(observations)
    st.caption(f"FIELD NOTES  /  {plot_id.upper()}")
    top_left, top_right = st.columns([1.4, 0.6], vertical_alignment="center")
    with top_left:
        st.title(f"{plot_id} at a glance", icon=":material/eco:")
        st.write(PLOTS[plot_id])
    with top_right:
        st.badge("SIMULATED FIELD DATA", icon=":material/science:", color="orange")

    if not frame.empty:
        frame["date"] = pd.to_datetime(frame["date"])
        recent = frame.tail(7)
        summary = st.columns(4)
        summary[0].metric("Rainfall · 7 days", f"{recent['rainfall_mm'].sum():.1f} mm", border=True)
        summary[1].metric("Average humidity", f"{recent['humidity_pct'].mean():.0f}%", border=True)
        summary[2].metric("Average temperature", f"{recent['temp_c'].mean():.1f} °C", border=True)
        summary[3].metric("Most recent reading", frame["date"].iloc[-1].strftime("%d %b"), border=True)

    left, right = st.columns([1.55, 0.85], gap="large")
    with left:
        with st.container(border=True):
            chart_head, chart_select = st.columns([1.2, 0.8], vertical_alignment="center")
            with chart_head:
                st.subheader("Field conditions", icon=":material/monitoring:")
                st.caption("Explore recent observations")
            with chart_select:
                measure = st.selectbox("Measure", ["Rainfall", "Humidity", "Temperature"], label_visibility="collapsed", key="measure")
            days = st.pills("Time window", [7, 14, 30], default=14, format_func=lambda n: f"{n} days", key="days_window")
            days = days or 14
            columns = {
                "Rainfall": ("rainfall_mm", "Rainfall (mm)", "Daily rainfall across the selected window"),
                "Humidity": ("humidity_pct", "Humidity (%)", "Daily humidity across the selected window"),
                "Temperature": ("temp_c", "Temperature (°C)", "Daily temperature across the selected window"),
            }
            value_col, label, alt = columns[measure]
            window = frame.tail(days)
            st.line_chart(window, x="date", y=value_col, y_label=label, alt=alt)
            with st.expander("View observation journal", icon=":material/notes:"):
                display = window[["date", "rainfall_mm", "humidity_pct", "temp_c", "days_since_last_spray", "inspection_note", "entered_by"]].copy()
                display.columns = ["Date", "Rain (mm)", "Humidity (%)", "Temperature (°C)", "Days since spray", "Inspection note", "Entered by"]
                st.dataframe(display, hide_index=True, width="stretch", alt="Weather observations and inspection notes for this plot")

    with right:
        result = st.session_state.current_recommendation
        if result and result.get("plot_id") != plot_id:
            result = None
        if result:
            saved = db.get_decision(result["id"])
            result["pending"] = bool(saved and saved["human_decision"] is None)
            with st.container(border=True):
                st.badge("Awaiting your review" if result["pending"] else "Decision recorded", icon=":material/pending:" if result["pending"] else ":material/check_circle:", color="orange" if result["pending"] else "green")
                st.subheader(f"Suggested: {result['action'].title()}", icon=ACTION_ICONS.get(result["action"]))
                st.write(result["rationale"])
                scores = st.columns(2)
                scores[0].metric("Confidence", f"{result['confidence']:.0%}")
                scores[1].metric("Risk", result["risk_bucket"].title())
                st.caption("Inspection required" if result["gated"] else "Confidence gate passed")
                with st.expander("Recommendation evidence", expanded=True, icon=":material/lightbulb:"):
                    for evidence in result["evidence"]:
                        st.markdown(f"- {evidence}")
                    citations = result["cited_case_ids"]
                    st.caption("Past override cases: " + ", ".join(f"#{case_id}" for case_id in citations) if citations else "No similar override cases cited.")

                if result["pending"] and can_review:
                    st.markdown("**Record your decision**")
                    actions = [choice for choice in ("spray", "wait", "inspect") if choice != result["action"]]
                    with st.form(f"human-review-{result['id']}"):
                        choice = st.selectbox("Your decision", ["Keep suggestion", *actions])
                        reason = st.text_input("Reason (required for an override)", placeholder="Add context for the decision log")
                        submitted = st.form_submit_button("Save decision", type="primary", icon=":material/how_to_reg:", width="stretch")
                    if submitted:
                        if choice == "Keep suggestion":
                            db.record_human_decision(result["id"], result["action"])
                            st.toast("Approval added to the decision journal.", icon=":material/check_circle:")
                            st.rerun()
                        elif not reason.strip():
                            st.error("Add a short reason for this override.")
                        else:
                            db.record_human_decision(result["id"], choice, reason.strip())
                            st.toast("Override saved with your reason.", icon=":material/history:")
                            st.rerun()
                elif result["pending"]:
                    st.info("Your role is view-only. You can review the suggestion but cannot record a decision.")
                else:
                    decision_text = f"Recorded decision: **{result.get('human_decision') or result['action']}**"
                    if result.get("human_reason"):
                        decision_text += f" · {result['human_reason']}"
                    st.success(decision_text)
                if can_review and st.button("Refresh recommendation", icon=":material/refresh:", width="stretch"):
                    with st.spinner("Reviewing recent conditions…"):
                        st.session_state.current_recommendation = create_and_log_recommendation(plot_id)
                    st.rerun()
        else:
            with st.container(border=True):
                st.badge("HUMAN REVIEW REQUIRED", icon=":material/person_check:", color="blue")
                st.subheader("A clearer next step")
                st.write("Generate a fresh reading from the latest observations. Review the evidence before recording any decision.")
                st.caption("The assistant offers a suggestion; it never acts on the plot.")
                st.caption("Live-model requests contain weather measurements and decision labels only. Field notes and account emails are excluded.")
                if can_review and st.button("Review this plot", type="primary", icon=":material/psychology:", width="stretch"):
                    with st.spinner("Reviewing recent conditions…"):
                        st.session_state.current_recommendation = create_and_log_recommendation(plot_id)
                    st.rerun()
                elif not can_review:
                    st.caption("Your role is view-only. You can read plot conditions and the decision journal.")
    if st.session_state.get("auth_role") in {"inputer", "manager", "administrator"}:
        st.space("small")
        with st.container(border=True):
            st.subheader("Enter a field observation", icon=":material/edit_note:")
            st.caption("Inputers, managers, and administrators can add a dated reading. Existing plot data is not overwritten.")
            with st.form(f"field_observation_{plot_id}", clear_on_submit=True):
                date_col, rain_col, humidity_col = st.columns(3)
                with date_col:
                    observed_on = st.date_input("Observation date")
                with rain_col:
                    rainfall = st.number_input("Rainfall (mm)", min_value=0.0, max_value=1000.0, value=0.0, step=0.5)
                with humidity_col:
                    humidity = st.number_input("Humidity (%)", min_value=0.0, max_value=100.0, value=70.0, step=1.0)
                temp_col, spray_col = st.columns(2)
                with temp_col:
                    temperature = st.number_input("Temperature (°C)", min_value=-20.0, max_value=60.0, value=25.0, step=0.5)
                with spray_col:
                    days_since_spray = st.number_input("Days since last spray", min_value=0, max_value=3650, value=14, step=1)
                note = st.text_input("Inspection note (optional)", max_chars=500)
                submitted = st.form_submit_button("Save observation", type="primary", icon=":material/save:")
            if submitted:
                if observed_on > date.today():
                    st.error("The observation date cannot be in the future.")
                else:
                    try:
                        db.add_weather_observation(plot_id, {
                            "date": observed_on.isoformat(), "rainfall_mm": rainfall,
                            "humidity_pct": humidity, "temp_c": temperature,
                            "days_since_last_spray": days_since_spray, "inspection_note": note.strip(),
                        }, st.user.get("email", ""))
                    except db.INTEGRITY_ERRORS:
                        st.error("An observation already exists for this plot and date.")
                    else:
                        st.success("Observation saved to the field database.")
                        st.rerun()
    st.caption("Prototype only · Weather is simulated · Agronomy thresholds are unverified placeholders")


def show_journal():
    st.caption("FIELD OVERVIEW  /  DECISION JOURNAL")
    st.title("Decision journal", icon=":material/history:")
    st.write("A transparent record of suggestions, grower decisions, and the reasons behind overrides.")
    rows = db.audit_log()
    if not rows:
        st.info("The journal is empty. Open a plot and create its first reading.", icon=":material/auto_stories:")
        return
    pending_count = sum(row["human_decision"] is None for row in rows)
    recorded_count = len(rows) - pending_count
    journal_metrics = st.columns(3)
    journal_metrics[0].metric("Field readings", len(rows), border=True)
    journal_metrics[1].metric("Awaiting review", pending_count, border=True)
    journal_metrics[2].metric("Grower decisions", recorded_count, border=True)
    records = []
    for row in rows:
        records.append({
            "#": row["id"], "Plot": row["plot_id"], "Time": row["ts"],
            "Risk": row["risk_bucket"].title(), "Suggestion": row["recommendation"].title(),
            "Confidence": row["confidence"], "Gate": "Inspect" if row["gated"] else "Clear",
            "Human decision": (row["human_decision"] or "Awaiting review").title(),
            "Reason": row["human_reason"] or "—",
            "Evidence": "; ".join(
                row["evidence_json"] if isinstance(row["evidence_json"], list)
                else json.loads(row["evidence_json"])
            ),
        })
    journal = pd.DataFrame(records)
    filters = st.columns([1, 1, 2], vertical_alignment="bottom")
    with filters[0]:
        plot_filter = st.selectbox("Plot", ["All plots", *PLOTS.keys()])
    with filters[1]:
        decision_filter = st.selectbox("Status", ["All decisions", "Awaiting review", "Recorded"])
    if plot_filter != "All plots":
        journal = journal[journal["Plot"] == plot_filter]
    if decision_filter == "Awaiting review":
        journal = journal[journal["Human decision"] == "Awaiting Review"]
    elif decision_filter == "Recorded":
        journal = journal[journal["Human decision"] != "Awaiting Review"]
    with st.container(border=True):
        st.dataframe(
            journal, hide_index=True, width="stretch",
            alt="Decision journal with recommendations, confidence, human responses, and reasons",
            column_config={
                "Confidence": st.column_config.ProgressColumn("Confidence", min_value=0, max_value=1, format="percent"),
                "Evidence": st.column_config.TextColumn("Evidence", width="large"),
                "Reason": st.column_config.TextColumn("Reason", width="medium"),
            },
        )


if not st.session_state.started:
    show_home()
    st.stop()

if not st.user.get("is_logged_in", False):
    clear_mfa_state()
    show_authentication()
    st.stop()

if not require_authenticator():
    st.stop()

show_sidebar()
st.space("small")
if st.session_state.workspace_view == "Plot monitor":
    show_plot_picker()
    show_plot_monitor(st.session_state.selected_plot)
elif st.session_state.workspace_view == "Decision journal":
    show_journal()
elif st.session_state.workspace_view == "Account directory":
    show_account_directory()
else:
    show_backup_report()
