# Manager Company Staff Account management

The Manager page reuses the Admin account-management component, including cards, search, role/status/zone filters, pagination, profile details, photo display, and status-confirmation dialogs. The Manager wrapper omits creation, editing, and invitation/resend controls. The existing Admin page keeps its capabilities and routes.

The Manager zone filter is available for All roles as well as individual roles, and its selection is retained when changing role tabs. Workers and Delivery Staff match their registered zone; Supervisors match a currently effective active zone assignment. The grouped zone condition combines with search, account status, role and verification restrictions. Clearing filters restores all zones. Admin filter behavior is unchanged.

Manager-only routes:

| Method | Path                                                 | Purpose                           |
| ------ | ---------------------------------------------------- | --------------------------------- |
| GET    | `/manager/staff-accounts`                            | Verified staff directory          |
| GET    | `/manager/staff-accounts/{account}/photo`            | Scoped staff photo                |
| GET    | `/manager/staff-accounts/{account}/responsibilities` | Current responsibility warnings   |
| PUT    | `/manager/staff-accounts/{account}/status`           | Confirmed activation/deactivation |

`ManagerStaffAccess` requires a current active Manager identity, a valid session fingerprint, completed onboarding, and the existing authoritative verification checks. Targets must be Supervisors, Outside Workers, or Delivery Staff with a matching subtype, completed onboarding, verified email, established password, and an existing photo owned by that identity. Outside Worker coordinates must satisfy `StaffOnboarding::verified`. These target checks deliberately do not require an active account: verified deactivated staff remain visible and can be reactivated.

Eligibility is applied before pagination and is repeated for photo/responsibility requests and under row locks during status submission. Excluded target UUIDs return 404. No Manager create/edit/resend routes exist, and Admin routes retain Admin-only authorization. Status requests reject identity/profile fields.

`ChangeAccountStatus` shares the original lifecycle validation, confirmation, meaningful reason, optimistic status check, audit entries, reset-token deletion, remember-token rotation, and session revocation with Admin. It takes the existing lifecycle advisory lock and reauthorizes the actor inside the transaction. Failed auditing rolls back the status and token changes. Historical business records and onboarding/profile information are not rewritten.

Manager deactivation additionally blocks unexpired active zone assignments (including future linked renewals), scheduled/in-progress journeys, planned/in-progress Stock commitments, and outstanding or unresolved Worker/Driver item custody. Custody uses the existing item-evidence interpreter. Responsibility checks run again at submission; the confirmation dialog is advisory until this authoritative recheck. Admin's established warning-and-confirmation behavior is preserved.

Future workforce and operational writers must continue locking/rechecking account and subtype eligibility before making commitments. This feature does not implement those modules or alter the shared schema.

Photo existence requires filesystem verification. Candidate identities are screened before pagination, so large directories incur per-candidate verification work. There is no cached verification flag that could expose an account after its photo or onboarding eligibility changes.

The original development and manual databases must not be reset for this feature. Automated feature tests use only the guarded PostgreSQL `iomdms_test` connection. Manual staff without completed verification will correctly be absent; do not fabricate photos or complete onboarding to populate the page.
