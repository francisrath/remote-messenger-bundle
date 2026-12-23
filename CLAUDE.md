# remote-messenger-bundle – context for Claude Code

A generic Symfony bundle: the application sends Messenger messages to remote clients that connect
outbound (behind NAT, on a LAN, on devices); clients register, fetch, ack/reject and reply over HTTPS.
README.md is the design and the wire protocol (v1). It is the spec: change it first when the design changes.

## Background
- Successor of the closed Part-DB draft PRs #1627/#1628/#1653. Part-DB's maintainer (jbtronics) asked on
  Part-DB/Part-DB-server#1625 for a generic, layered bundle outside Part-DB core, with Part-DB only sending
  app-level messages ("print XY"). Part-DB adds a `PrintLabels` message, UI and permissions in its own PR.
- First client: pdb-print (Go, github.com/francisrath/pdb-print, `internal/source/agentjobs` speaks the old
  #1627 API and moves to this protocol).
- Licence MIT. The repo may later be transferred to jbtronics or the Part-DB org.

## Decisions
- Generic: no Part-DB or printing concepts in the bundle. Examples in docs stay varied (printing, pick-by-light,
  scales, desktop helpers).
- Follow jbtronics' bundle conventions (settings-bundle, 2fa-webauthn): `type: symfony-bundle`, PHP ^8.2,
  Symfony ^7.4|^8.0, `config/services.php`, an Interface for each service, a `#[MappedSuperclass]` entity
  the app extends (the app owns table and migrations), PHPStan with strict rules, PHPUnit, CI on PHP 8.2-8.5,
  docs site under `docs/` later, UPGRADE.md once released.
- Improvements over them: JSON Schemas for the protocol in `schema/`, checked by tests; CI against SQLite,
  MariaDB and PostgreSQL; RFC 9457 problem responses; protocol version header.
- Messages live in the bundle's own table `remote_messages` (a read-only entity for the schema and for reading;
  `MessageStore` writes it with DBAL). Messenger is only used for dispatching. Its Doctrine transport was dropped
  as storage: no count of timeout redeliveries, a new id per retry, no status after ack, PHP-serialized bodies.
- State changes are single UPDATEs that name the state they start from; no locks, no platform-specific SQL.
  Never flush the application's entity manager while dispatching.
- A change and its event share a transaction, so a failing listener undoes the change.
- No worker, no cron: messages expire or fail when somebody looks (fetch, heartbeat, `MessageTrackerInterface`).
  Finished messages are purged with the client's heartbeat.
- At-least-once delivery both ways: the message id (UUIDv7) stays the same over redelivery and retry, `attempt`
  counts all deliveries up to `max_attempts`; clients send their own UUID with each inbound message.
- `holding` in a fetch releases what the client no longer works on, so a restarted client doesn't wait.
- A late ack wins over expired and failed: the client did the work.
- Rejected messages stay in the table as rejected; they don't go to Messenger's failure transport, whose retry
  would handle them in the application.
- The protocol version is only in the `Remote-Messenger-Protocol` header (which also blocks cross-site requests).
- Columns hold UTC; the entity's getters convert, because Doctrine reads them in PHP's default time zone.
- Auth is the host firewall (stateless tokens recommended); voters REMOTE_CLIENT_REGISTER/CONSUME/SEND/MANAGE.
- The owner is mapped by the app's entity (setOwner/isOwnedBy, typically a ManyToOne), never stored as a
  user identifier string, so renaming users keeps their clients. Per-owner listing uses the repository if it
  implements RemoteClientRepositoryInterface. Each client has a random key that identifies it in stamps.
- `name` is what the client calls itself, `label` what the application calls it; heartbeats only change the name.
- Expected client errors are returned as problem responses, never thrown, so they aren't logged as errors.
- Long poll stays a once-a-second check; Postgres LISTEN/NOTIFY is on the roadmap, not in v1.
- No Mercure in v1 (long poll only); optional wake-up later.
- No temporary or stop-gap code. Pre-release: no backwards-compatibility shims.

## Conventions
- Conventional commits, no AI attribution lines. PR descriptions end with the AI-use line.
- Tests never need network access beyond the test databases.
