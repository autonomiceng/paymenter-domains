# Local account enrollment

NameSilo can use explicit local enrollment instead of a provider identity verifier. Set
`domains.namesilo_account.environment` to `test` or `live` in deployment configuration, then use
the reviewed **Connect** action. The same setting installs the account's readers and, once
accepted, its [runtime](namesilo-admitted-transport.md).

One bounded interactive `getAccountBalance` read authenticates the submitted API key. No default
contact email, account ownership or provider account ID is inferred. The stored identity is a
random local identifier; a credential hash never supplies identity. Enom verifies identity at the
provider.

The account, registrar and environment remain immutable. Credentials, enrollment metadata and
audit are encrypted. Rotation keeps the local identity, account fingerprint, holdings, budget
lineage and confirmed live site, and leaves **Registrar requests** as staff left them. The same currently enrolled key cannot
create another local account in the same environment. Because the provider supplies no identity
proof, different keys cannot establish whether two local enrollments refer to the same provider
account; operators must rotate an existing account rather than enroll it again.

Authentication runs outside locks. The actor-bound single-use review rechecks its original
settings snapshot before saving; concurrent changes refuse the save. Local enrollment requires
this review even for direct callers. Live readers still require explicit HTTPS site confirmation;
a copied site cannot rotate the original account.

The encrypted enrollment record (`domains_local_account_enrollment`) decides whether an account works.
Some TEST accounts were first connected by an older balance-only enrollment and keep that identity.
With the record they work and rotate like any other. Without it every read and send refuses before a
call, and so does a new key: connect a new registrar account, which can use the same key.

`AccountBindings::credentialRevision(binding)` captures the current opaque local credential
revision. Credential-bound work must recheck it with `requireCredentialRevision` before saving or
sending; rotation, direct credential edits and a changed live site invalidate stale work. Enrollment
enables no feature. Local enrolled accounts
use configuration checks instead of default-contact-email acceptance; per-owner contact/profile
proof is still required by the operation engine.
