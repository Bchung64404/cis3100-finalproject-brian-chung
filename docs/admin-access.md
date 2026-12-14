# Administrator registration and approval

`adminRegister.php` creates a new account with the `admin_pending` role. Links
from the sign-in and regular registration pages open this form. Both registration
routes share validation, CSRF protection, password hashing, verification emails,
and the same form styling. The entry point sets the role; submitted role fields
cannot grant additional privileges. Regular registration always creates a `user`.

Applicants verify their email and complete the existing authenticator setup/sign-in
flow. They can use the dashboard while waiting, where an approval notice appears.
`admin_pending` grants no administrator permissions. Verifying an email never
changes the role.

An existing administrator opens **Admin** from the dashboard or navigation:

- Pending requests appear first. **Approve administrator** requires a verified
  email and changes `admin_pending` to `admin`.
- **Revoke request** changes a pending applicant to `user`.
- **Revoke administrator** changes another administrator to `user`.
- Regular user and moderator roles remain editable. That editor cannot grant
  administrator access or bypass the pending-request workflow.

Role changes require an authenticated administrator and a valid CSRF token.
The database transaction locks and checks both the acting and target accounts,
rejects self-changes, and validates the current target role. A revoked actor cannot
use a stale session or page to change another account. Concurrent mutual
revocations cannot revoke both administrators. Database errors roll back the
change and display a retry message.

Permission checks read the database on every request, so approval and revocation
apply to existing sessions on their next request. Revocation preserves ordinary
account access. A request that has already completed cannot be recalled.
The console does not expose verification tokens, authenticator secrets, or codes.

## Database and first administrator

No schema migration is required: `users.Role` is already `VARCHAR(20)`, which fits
`admin_pending`. Existing users keep their roles. Normal deployment of the updated
PHP files is sufficient; application images must be rebuilt when serving files
copied into the image.

At least one existing administrator is needed to approve applications. On a fresh
installation, the database operator must provision the first administrator after
creating and verifying a trusted account through the regular registration flow.
For example, using the intended account's actual ID through a trusted database
connection:

```sql
UPDATE users
SET Role = 'admin'
WHERE userID = <trusted_account_id> AND EmailVerified = 1;
```

This is a deliberate one-time operator action; public registration never creates
an approved administrator. Existing accounts cannot submit a second registration
with the same email address. A revoked request is closed and cannot be reapproved
by replaying an old form.

## Validation

The local `tests/admin-workflow.php` suite runs real HTTP requests and production
role-update functions against a fresh disposable MySQL database. It checks role
tampering, validation, CSRF, duplicate emails, email verification, 2FA setup,
pending access, approval, revocation of existing sessions, self-change prevention,
stale actions, moderator updates, and concurrent mutual revocation. It refuses a
database name other than `admin_workflow_test`; the schema must initially be empty.
SMTP delivery is not tested. The existing unit suite remains
`php tests/unit/run.php`.

The test scripts remain local because `/tests/` is ignored by this repository's
existing Git policy.
