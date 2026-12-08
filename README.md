# Remote Messenger Bundle

> **Status: draft v1, not released.** The bundle implements the design and wire protocol below; names, routes
> and fields may still change before the first release.

Remote Messenger lets a Symfony application send [Messenger](https://symfony.com/doc/current/messenger.html)
messages to **remote clients that it cannot reach itself**: programs behind NAT, on a home or office LAN,
on a phone, or on a microcontroller. The clients connect *outbound* to the application, fetch their messages
over plain HTTPS, acknowledge them and can send answers back. The application stays the hub and needs no
extra infrastructure: no broker, no worker process, no cron job and no open port on the client's side.

```php
// In the application: send a message to one remote client, like any other Messenger message
$bus->dispatch(new LocateBin(binId: 42), [new ToClientStamp($client), new ExpiresAfterStamp(seconds: 60)]);
```

```http
# On the client: fetch, handle, acknowledge
POST /remote-messenger/v1/clients/3f6c…/fetch      → {"messages": [{"id": "981", "type": "locate_bin", "body": {"bin_id": 42}, …}]}
POST /remote-messenger/v1/clients/3f6c…/messages/981/ack
```

## Why

A web application often has to hand work to something it can't call:

* a **label printer agent** on a PC or Raspberry Pi next to the printer (the first user of this bundle is
  [pdb-print](https://github.com/francisrath/pdb-print), the print agent for [Part-DB](https://github.com/Part-DB/Part-DB-server));
* **pick-by-light** controllers (an ESP32 or WLED strip lighting the bin of a storage location);
* **bench hardware** such as a scale or a barcode scanner station;
* **desktop helpers** that open files, run local tools or sync data;
* anything else on a private network, while the application runs elsewhere (a hosted server, a VPS, a container).

The usual tools don't fit well here:

| | Works through NAT | Per-client queue, ack and retry | Extra infrastructure |
|---|---|---|---|
| Webhooks (`symfony/webhook`) | no, the receiver must be reachable | partly (retries by the sender) | none |
| Mercure / SSE | yes | no, it's publish/subscribe without acknowledgement | a hub |
| MQTT, AMQP, Redis streams | yes | yes | a broker the clients can reach |
| **Remote Messenger** | **yes** | **yes** | **none: the application's own database** |

The bundle is deliberately generic: it knows clients, messages and deliveries, never what a message means.
The application defines its messages (`PrintLabels`, `LocateBin`, `WeighLot`, …) and its permissions on top.

## Features

* **Messenger-native:** dispatch with a `ToClientStamp`; middleware, handlers, serialization and the failure
  transport work as usual.
* **Outbound-only clients:** register, fetch (short or long poll), acknowledge, reject and reply over HTTPS
  with JSON. Clients can be written in any language; the protocol is specified below.
* **No worker, no cron:** dispatching is a database insert in the request; fetching and expiry happen in the
  clients' requests. Runs on any host the application runs on, shared hosting included.
* **One queue per client,** isolated: a client only ever sees and acknowledges its own messages.
* **At-least-once delivery** with redelivery of unacknowledged messages, retry on reject, and **message
  expiry** (a stale "print this label" must not print hours later).
* **Replies and client events** come back as Messenger messages on the application's bus.
* **Stable wire names** (`#[AsRemoteMessage('print_labels')]`): clients never see PHP class names, and
  classes can be renamed without breaking clients.
* **Security through the host:** authentication is the application's firewall; voters decide who may own,
  consume from and send to a client. Optional admin approval of new clients.
* **Pluggable queue storage** (Doctrine DBAL by default, through Messenger's public Doctrine transport
  factory); other backends can be added without touching the protocol.
* **Events** for delivery, acknowledgement, failure, expiry and client registration, so the application can
  show job status or history.
* A web profiler panel and console commands (`remote-messenger:clients`, `remote-messenger:send`) for debugging.

## Requirements

* PHP 8.2 or higher
* Symfony 7.4 or higher (compatible with Symfony 8.0)
* `symfony/messenger`, `symfony/doctrine-messenger`, `symfony/security-bundle`, `doctrine/orm` 3 and
  `doctrine/doctrine-bundle`
* SQLite, MySQL/MariaDB or PostgreSQL

## Installation

```bash
composer require francisrath/remote-messenger-bundle
```

If you are using Symfony Flex, the bundle is enabled automatically. Otherwise add it to `config/bundles.php`:

```php
return [
    // ...
    RemoteMessenger\RemoteMessengerBundle::class => ['all' => true],
];
```

## Setup

**1. Create the client entity.** The bundle ships a mapped superclass with every field it needs; your entity
adds an id and the owner, the user that registered the client, mapped the way your application maps users:

```php
use App\Repository\RemoteClientRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use RemoteMessenger\Entity\AbstractRemoteClient;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity(repositoryClass: RemoteClientRepository::class)]
#[ORM\Table(name: 'remote_clients')]
#[ORM\UniqueConstraint(name: 'remote_client_owner_uuid', columns: ['owner_id', 'uuid'])]
class RemoteClient extends AbstractRemoteClient
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column(type: Types::INTEGER)]
    protected int $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $owner;

    public function setOwner(UserInterface $owner): void   // called once, when the user registers the client
    {
        \assert($owner instanceof User);
        $this->owner = $owner;
    }

    public function isOwnedBy(UserInterface $user): bool
    {
        return $user instanceof User && $user->getId() === $this->owner->getId();
    }
}
```

A client is identified by its owner together with its UUID, hence the named unique constraint, which a mapped
superclass can't declare itself. Because the owner is a relation, renaming a user keeps their clients. The
bundle creates clients with `new RemoteClient($uuid, $createdAt)` and then calls `setOwner()`, so keep that
constructor.

To list a user's clients, `RemoteClientManagerInterface::findByOwner()` uses the entity's repository if it
implements `RemoteClientRepositoryInterface` (one query); otherwise it loads all clients and asks `isOwnedBy()`:

```php
final class RemoteClientRepository extends ServiceEntityRepository implements RemoteClientRepositoryInterface
{
    // …
    public function findByOwner(UserInterface $owner): array
    {
        return $this->findBy(['owner' => $owner], ['name' => 'ASC']);
    }
}
```

Register the superclass mapping (or use `auto_mapping`) and create a migration as usual. The migration also
creates Messenger's `messenger_messages` table that holds the queues: the bundle adds it to the schema Doctrine
generates, so a schema diff never drops it.

```yaml
# config/packages/doctrine.yaml
doctrine:
  orm:
    mappings:
      RemoteMessengerBundle:
        type: attribute
```

**2. Add the transport and route your messages to it:**

```yaml
# config/packages/messenger.yaml
framework:
  messenger:
    transports:
      remote: 'remote-messenger://'   # per-client queues, in the connection set by remote_messenger.connection
    routing:
      App\Message\LocateBin: remote
```

**3. Name the messages clients see:**

```php
use RemoteMessenger\Attribute\AsRemoteMessage;

#[AsRemoteMessage('locate_bin')]                 // application → client
final class LocateBin
{
    public function __construct(public readonly int $binId) {}
}

#[AsRemoteMessage('bin_located', inbound: true)] // client → application, must be allowed explicitly
final class BinLocated
{
    public function __construct(public readonly int $binId, public readonly bool $found) {}
}
```

Bodies are (de)normalized with the Symfony Serializer, so the client sees `{"bin_id": 42}`.

**4. Protect the endpoints with your firewall** and decide who may do what with a voter (see
[Security](#security)):

```yaml
# config/packages/security.yaml
security:
  firewalls:
    remote_messenger:
      pattern: ^/remote-messenger/
      stateless: true
      access_token: { token_handler: App\Security\ApiTokenHandler }
```

```yaml
# config/routes/remote_messenger.yaml
remote_messenger:
  resource: '@RemoteMessengerBundle/config/routes.php'
  prefix: /remote-messenger
```

## Configuration

```yaml
# config/packages/remote_messenger.yaml
remote_messenger:
  client_class: App\Entity\RemoteClient

  # The Doctrine DBAL connection whose messenger_messages table holds the client queues
  connection: default

  # Who may register a new client: "open" (anyone the voter allows) or "approval" (new clients receive
  # nothing until RemoteClientManagerInterface::approve() was called, e.g. from an admin page)
  registration: open

  # Long polling: the longest a fetch may wait for a message. 0 turns long polling off (clients poll).
  # Each waiting fetch holds a PHP worker, so keep it short on hosts with few workers.
  long_poll_max_seconds: 20

  # A client counts as online if it fetched or sent a heartbeat within this many seconds
  online_window_seconds: 90

  # A fetched message that is neither acknowledged nor rejected is delivered again after this many seconds
  redeliver_after_seconds: 120

  # Default lifetime of a message without an ExpiresAfterStamp (null: never expires)
  default_ttl_seconds: null

  # Limits for request bodies and client metadata
  max_body_bytes: 65536
  max_metadata_bytes: 16384
```

## Usage

### Sending messages

```php
use RemoteMessenger\Stamp\ToClientStamp;
use RemoteMessenger\Stamp\ExpiresAfterStamp;

$bus->dispatch(new LocateBin(42), [
    new ToClientStamp($client),             // a RemoteClientInterface or its UUID
    new ExpiresAfterStamp(seconds: 60),     // optional
]);
```

Before queueing, the transport checks that the client exists, is approved and lists the message's type in its
`capabilities`, and, if a user is logged in, that the user is granted `REMOTE_CLIENT_SEND` on the client
(without a security token, e.g. in a console command or a worker, the application itself sends). Otherwise
`dispatch()` throws. A message without a `ToClientStamp` is refused rather than broadcast.

`ToClientStamp` takes the client or its UUID; a UUID that several users registered is refused as ambiguous.
The envelope `dispatch()` returns carries a `TransportMessageIdStamp` whose id is the message id the client
sees, so the application can follow the message through the events below.

### Handling replies and client messages

Inbound messages arrive on the application's bus with a `FromClientStamp`, inside the client's request:

```php
#[AsMessageHandler]
final class BinLocatedHandler
{
    public function __invoke(BinLocated $message, FromClientStamp $from, ?ReplyToStamp $replyTo = null): void { /* … */ }
}
```

The stamps are passed to the handler as extra arguments (a `HandlerArgumentsStamp`); handlers that don't
need them simply don't declare them. `RemoteClientManagerInterface::findByQueueName($from->queueName)` loads
the client that sent the message.

Route them to an async transport if handling is slow.

### Knowing what happened

The bundle dispatches Symfony events the application can listen to:

| Event | When |
|---|---|
| `ClientRegisteredEvent`, `ClientUpdatedEvent` | a client registered or changed its name, capabilities or metadata |
| `MessageQueuedEvent` | the application queued a message for a client (with the id the client will see) |
| `MessageFetchedEvent` | a client received a message (again on each redelivery) |
| `MessageAcknowledgedEvent` | the client acknowledged it, with its optional result |
| `MessageRejectedEvent` | the client rejected it, with its reason and whether it will be retried |
| `MessageReceivedEvent` | a client sent a message to the application and it was dispatched on the bus |
| `MessageExpiredEvent` | it expired before it was acknowledged, or its client was deleted; it is never delivered again |

Use them to show job status ("printed", "printer offline", "expired") or keep a history; the bundle itself
keeps no history after a message is acknowledged.

### Managing clients

`RemoteClientManagerInterface` lists clients (per owner), tells whether one is online and how many messages wait
for it, approves, renames and deletes them. Deleting a client drops its queue.

### Debugging

* With the web profiler (`symfony/web-profiler-bundle`, usually in dev), a **Remote Messenger** panel shows per
  request which endpoint a client called and its answer (status and problem type), the messages queued for
  clients (type, client, id, expiry), the messages clients fetched, acknowledged or rejected, and the messages
  clients sent to the application. Without the profiler the panel's collector isn't registered.
* `bin/console remote-messenger:clients` lists the clients with their state and pending messages;
  `bin/console remote-messenger:send <uuid> <type> '<json body>'` queues a message for a client.

## Wire protocol (v1)

Everything a client implementer needs is in this section. Machine-readable JSON Schemas and example exchanges
live in [`schema/`](schema/), and the test suite checks the server against them.

### Conventions

* Base URL: the application's prefix plus `/v1`, e.g. `https://partdb.example.org/remote-messenger/v1`.
* HTTPS, `Content-Type: application/json` on every request with a body; all state-changing requests are `POST`
  or `DELETE`.
* Authentication is whatever the application's firewall expects, typically `Authorization: Bearer <token>`.
* Each request carries `Remote-Messenger-Protocol: 1`. The server answers with the protocol versions it
  supports in the same header; a missing or unsupported version gets `400`.
* Errors use [RFC 9457](https://www.rfc-editor.org/rfc/rfc9457) problem details
  (`application/problem+json`) with a stable `type`: `urn:remote-messenger:error:` followed by one of the
  names in [Status codes](#status-codes), e.g. `urn:remote-messenger:error:client-not-approved`. Errors the
  application's firewall answers itself (such as a `401` for a bad token) may come in its own format.
  The endpoints answer client errors (4xx) directly instead of throwing, so they aren't logged as
  application errors or reported to error trackers.
* Unknown JSON fields must be ignored by both sides, so fields can be added within v1.
* Times are RFC 3339 in UTC.

### Client identity

A client generates a random **UUID** once and keeps it. Together with the authenticated user it identifies
the client: two users can't collide, and a user can't reach another user's client. Registering again with
the same UUID updates the client.

### Endpoints

| Method and path | Purpose |
|---|---|
| `PUT /clients/{uuid}` | Register or update; also the heartbeat |
| `POST /clients/{uuid}/fetch` | Get pending messages (short or long poll) |
| `POST /clients/{uuid}/messages/{id}/ack` | Acknowledge a message, with an optional result |
| `POST /clients/{uuid}/messages/{id}/reject` | Reject a message, with a reason; optionally ask for a retry |
| `POST /clients/{uuid}/messages/{id}/extend` | Still working on it: postpone redelivery |
| `POST /clients/{uuid}/messages` | Send a message to the application (a reply or a client event) |
| `DELETE /clients/{uuid}` | Unregister and drop the queue |

#### Register: `PUT /clients/{uuid}`

```json
{
  "name": "Workshop Pi",
  "software": {"name": "pdb-print", "version": "0.9.0"},
  "capabilities": ["print_labels", "locate_bin"],
  "metadata": {"printers": [{"id": "ql810", "name": "Brother QL-810W", "online": true}]}
}
```

`capabilities` lists the wire names of the messages the client handles; the application can use it to decide
what to offer (and the bundle refuses to queue a message the client didn't list). `metadata` is free-form
application data, up to `max_metadata_bytes`, stored as it is.

Answer `200`:

```json
{
  "client": {"uuid": "3f6c…", "approved": true},
  "fetch": {"long_poll_max_seconds": 20, "suggested_interval_seconds": 30, "max_messages": 100, "redeliver_after_seconds": 120},
  "heartbeat_seconds": 60
}
```

`suggested_interval_seconds` is how often to fetch without long polling, `max_messages` the most one fetch
returns, and `redeliver_after_seconds` how long a fetched message stays reserved (see below).

With `registration: approval`, a new client gets `"approved": false` and an empty queue until an administrator
approves it; it should keep sending heartbeats.

#### Fetch: `POST /clients/{uuid}/fetch`

```json
{"wait_seconds": 20, "max_messages": 10}
```

Both fields are optional: `wait_seconds` defaults to 0 (answer at once), `max_messages` to 10 (at most 100).
The server answers as soon as at least one message is available, or after `wait_seconds` (capped by
`long_poll_max_seconds`) with an empty list. A fetch also counts as a heartbeat for the online state.

```json
{
  "messages": [
    {
      "id": "981",
      "type": "locate_bin",
      "body": {"bin_id": 42},
      "created_at": "2026-12-08T13:00:00Z",
      "expires_at": "2026-12-08T13:01:00Z",
      "attempt": 1,
      "reply_to": null
    }
  ]
}
```

`body` is the message object normalized with the Symfony Serializer (property names in snake_case).
`expires_at` is `null` for a message that never expires. `reply_to` is the id from a `ReplyToStamp` the
application put on the message, if any.

A fetched message is reserved for `redeliver_after_seconds`. Without an ack, reject or extend in that time it
is delivered again with the same `id`. Delivery is **at least once**, so clients must remember recently
handled ids and not act twice on the same id (for a printer: don't print the same label twice).
`attempt` counts the retries after a reject with `retry: true` (1 for the first delivery); such a retry is a
new delivery with a new `id`.

#### Acknowledge: `POST /clients/{uuid}/messages/{id}/ack`

```json
{"result": {"printed": 3}}
```

`result` is optional application data, passed on in `MessageAcknowledgedEvent`. Answer `204`. An id that
isn't in this client's queue (already acknowledged, expired, or another client's) also answers `204` and
changes nothing, so a retried request is harmless and nothing leaks about other queues.

#### Reject: `POST /clients/{uuid}/messages/{id}/reject`

```json
{"reason": "Printer ql810 is out of labels", "retry": false}
```

Both fields are optional. `retry: true` queues the message again, with a new id, after the delay of the
transport's retry strategy (`framework.messenger.transports.<name>.retry_strategy`), as long as that allows
another retry; `retry: false`, or no retries left, ends it. A message that ends this way goes to the
transport's failure transport (`framework.messenger.failure_transport`, or the transport's own
`failure_transport`), if there is one, as Messenger does for messages whose handling failed: with a
`SentToFailureTransportStamp` and an `ErrorDetailsStamp` holding the client's reason, so
`messenger:failed:show` lists it. (`messenger:failed:retry` would handle it in the application instead of
sending it to the client again; remove it with `messenger:failed:remove` or dispatch it anew.) Either way the
bundle dispatches `MessageRejectedEvent` (with `willRetry`). Answer `204`; an id that isn't in this client's
queue gets `404` (`message-not-found`).

#### Extend: `POST /clients/{uuid}/messages/{id}/extend`

No body. For long work: keeps the message reserved for another `redeliver_after_seconds` from now, without
acknowledging it; call it again before that runs out. Answer `204`, or `404` (`message-not-found`) if the
message is gone (acknowledged, expired, or already delivered again after the reservation ran out).

#### Send to the application: `POST /clients/{uuid}/messages`

```json
{"type": "bin_located", "body": {"bin_id": 42, "found": true}, "in_reply_to": "981"}
```

Only types marked `inbound: true` are accepted (others get `422`, `unknown-message-type`); a body that doesn't
denormalize into the message class gets `422` (`invalid-body`). The message is dispatched on the
application's default bus with a `FromClientStamp`; `in_reply_to` becomes a `ReplyToStamp`. Answer `202`.
The client must be approved (`409` otherwise).

#### Unregister: `DELETE /clients/{uuid}`

Answer `204`. Pending messages are dropped and reported as expired.

### Status codes

| Code | Problem type | Meaning for the client |
|---|---|---|
| `400` | `unsupported-protocol` | Send a `Remote-Messenger-Protocol` version the server supports |
| `401`, `403` | `unauthenticated`, `forbidden` | Check the token or permissions; don't retry in a loop |
| `404` | `client-not-found` | Unknown client: register again |
| `404` | `message-not-found` | Unknown message (on reject or extend): forget it |
| `409` | `client-not-approved` | The client isn't approved yet; keep sending heartbeats |
| `413` | `body-too-large`, `metadata-too-large` | Body or `metadata` too large |
| `422` | `invalid-body`, `invalid-client-uuid`, `unknown-message-type` | Fix the request |
| `429`, `503` | (from the application) | Back off (honour `Retry-After`) |
| `500` | `server-error` | Retry later |

## Security

* **Authentication** is the host application's: the bundle only needs an authenticated user. Use a stateless,
  token-based firewall for the endpoints. Session cookies would let other websites make a logged-in browser
  call them; as a second line, every request needs a JSON body or a custom header, which browsers can't send
  cross-site without a CORS preflight that the bundle never allows.
* **Authorization** goes through voters with these attributes, all with the client as subject (constants on
  `RemoteClientVoter`): `REMOTE_CLIENT_REGISTER` (may this user run a client), `REMOTE_CLIENT_CONSUME` (may
  this user fetch, acknowledge, reply and unregister for it), `REMOTE_CLIENT_SEND` (may the current user send
  messages to it), `REMOTE_CLIENT_MANAGE` (for the application's own admin pages). The bundle's
  `RemoteClientVoter` grants all of them to the client's owner only (`isOwnedBy()`). Add voters to grant more (for example to
  share a client with a group); to require more (for example a permission), replace the
  `RemoteMessenger\Security\RemoteClientVoter` service or use the `unanimous` access decision strategy.
* **Isolation:** each client has its own queue; acknowledging, rejecting or extending checks that the message
  belongs to the client's queue (the Doctrine transport alone acknowledges by id).
* **Content:** message bodies are stored in the application's database until acknowledged. Don't put
  secrets in them; send references the client can fetch with its own permissions.
* **Limits** on body and metadata size, long-poll time and messages per fetch (100); combine with
  `symfony/rate-limiter` for request rates.

## How it works

```mermaid
sequenceDiagram
    autonumber
    participant App as Application (request)
    participant DB as messenger_messages<br/>one queue per client
    participant Client as Remote client<br/>(behind NAT)

    Client->>App: PUT /clients/{uuid} (register, heartbeat)
    App->>DB: $bus->dispatch(msg, ToClientStamp)<br/>INSERT into the client's queue
    Client->>App: POST /fetch (long poll)
    App->>DB: receive from the client's queue
    App-->>Client: messages
    Note over Client: handles the message,<br/>skips ids it already handled
    Client->>App: POST /messages/{id}/ack
    App->>DB: delete the message
    Client->>App: POST /messages (reply)
    Note over App: dispatched on the bus<br/>with a FromClientStamp
```

* The `remote-messenger://` transport is a send-only Messenger transport. For each client it uses a Doctrine
  transport created through Messenger's public `DoctrineTransportFactory`, with its own `queue_name` (random,
  stored with the client), all in the shared `messenger_messages` table. No consumer process runs: the fetch
  endpoint receives from the client's queue inside the client's request. Messages are stored with
  Messenger's configured serializer and normalized to JSON only when a client fetches them.
* Expiry and online state are checked when they're needed (on fetch, on listing clients); nothing runs in
  the background. Long polling checks the queue once a second while it waits.
* The queue storage sits behind `QueueStorageInterface`, so other backends (for example Redis) can be added
  later without changing the protocol.

## Roadmap

* **v1:** the protocol above, Doctrine storage, events, console commands and JSON Schemas (done in this
  draft), and the web profiler panel; still to do: a minimal reference client used in the tests, docs under
  `docs/`.
* **Later, optional:** waking waiting fetches with PostgreSQL `LISTEN/NOTIFY` instead of checking the queue
  once a second; a push wake-up (Mercure or SSE) so clients don't need to hold a long poll; message priorities;
  ready-made Twig components for a client list and approval page.

## Development

```bash
composer install
vendor/bin/phpunit                      # SQLite by default; DATABASE_URL selects MariaDB or PostgreSQL
DATABASE_URL='mysql://root:root@127.0.0.1:3306/remote_messenger?serverVersion=11.8.0-MariaDB' vendor/bin/phpunit
vendor/bin/phpstan analyse
```

CI runs the test suite on PHP 8.2 to 8.5 against SQLite, MariaDB and PostgreSQL, and checks the server
against the JSON Schemas in `schema/`.

## License

Remote Messenger is licensed under the MIT License. See [LICENSE](LICENSE).
