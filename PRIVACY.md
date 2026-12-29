# Privacy and accessibility inventory

This inventory describes the current technical data flows, not a claim
of legal compliance. The operator owns lawful basis, notices, rights,
retention and any external processor arrangements.

| Processing | Storage | Access and recipients |
|---|---|---|
| Local accounts | Existing users table, username, email, password hash, privacy flag, creation time | Local maintenance; password hashes and email are not returned by discovery |
| Actors and keys | Existing actors table; public PEM in DB; private PEM in configured key directory | Public actor document and public key; private keys restricted to server maintenance |
| Federation history | Existing objects, followers, activities and delivery_queue tables | Existing local database; public objects and Atom feed only for public local accounts and public posts |
| Discovery and HTTP | Request metadata in existing server logs; limited service messages in the configured logger | Web host and configured logger; public discovery responses to requesting clients |
| Inbox | No incoming POST processing in this version | No inbound body stored or remote target fetched; GET returns legacy empty collection |

Older stored federation data and logs may contain personal data and
may have reached remote servers under the previous implementation.
They are not automatically deleted during upgrade. A controller needs
a demonstrable retention/deletion process for account, follower,
activity, object, queue and key records, including backups and remote
copies. The actual configured storage path, database permissions,
server TLS, recipient locations and retention must be reviewed.
Private PEM files belong outside web-accessible paths with restrictive
permissions; rotate compromised keys through a reviewed process.

The protocol endpoints emit machine-readable JSON or Atom, not a web
UI. Existing human profile and public site pages are governed by their
own plugins; accessibility of those pages is not established by this
protocol migration. Real federation, rights handling, key rotation and
live security testing have not been verified.
