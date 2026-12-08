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
- Queues: one Doctrine transport per client, created through Messenger's public `DoctrineTransportFactory`
  (`queue_name` per client, shared `messenger_messages` table). Never use the `@internal` Doctrine
  `Connection` directly. No worker, no cron: everything happens in requests.
- At-least-once delivery; clients dedupe by message id (the Doctrine row id, stable across redelivery after
  a timeout). Message expiry is enforced on fetch. `attempt` counts retries after reject (RedeliveryStamp):
  the Doctrine transport can't count timeout redeliveries.
- The queue connection is bundle config (`remote_messenger.connection`), not the DSN: the fetch endpoint has to
  know it without a transport. The DSN is just `remote-messenger://`.
- Auth is the host firewall (stateless tokens recommended); voters REMOTE_CLIENT_REGISTER/CONSUME/SEND/MANAGE.
- The owner is mapped by the app's entity (setOwner/isOwnedBy, typically a ManyToOne), never stored as a
  user identifier string, so renaming users keeps their clients. Per-owner listing uses the repository if it
  implements RemoteClientRepositoryInterface. Each client has a random queue_name that also identifies it in
  stamps.
- Final rejects go to Messenger's failure transport for the remote transport, if one is configured.
- Expected client errors are returned as problem responses, never thrown, so they aren't logged as errors.
- Long poll stays a once-a-second check; Postgres LISTEN/NOTIFY is on the roadmap, not in v1.
- No Mercure in v1 (long poll only); optional wake-up later.
- No temporary or stop-gap code. Pre-release: no backwards-compatibility shims.

## Conventions
- Conventional commits, no AI attribution lines. PR descriptions end with the AI-use line.
- Tests never need network access beyond the test databases.
