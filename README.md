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
POST /remote-messenger/clients/3f6c…/fetch      → {"messages": [{"id": "0197…", "type": "locate_bin", "body": {"bin_id": 42}, …}]}
POST /remote-messenger/clients/3f6c…/messages/0197…/ack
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

| | Works through NAT | Per-client messages, ack and retry | Extra infrastructure |
|---|---|---|---|
| Webhooks (`symfony/webhook`) | no, the receiver must be reachable | partly (retries by the sender) | none |
| Mercure / SSE | yes | no, it's publish/subscribe without acknowledgement | a hub |
| MQTT, AMQP, Redis streams | yes | yes | a broker the clients can reach |
| **Remote Messenger** | **yes** | **yes** | **none: the application's own database** |

The bundle is deliberately generic: it knows clients, messages and deliveries, never what a message means.
The application defines its messages (`PrintLabels`, `LocateBin`, `WeighLot`, …) and its permissions on top.

## Features

* **Messenger-native:** dispatch with a `ToClientStamp`; middleware, handlers and routing work as usual.
* **Outbound-only clients:** register, fetch (short or long poll), acknowledge, reject and reply over HTTPS
  with JSON. Clients can be written in any language; the protocol is specified below.
* **No worker, no cron:** dispatching is a database insert in the request; fetching and expiry happen in the
  clients' requests. Runs on any host the application runs on, shared hosting included.
* **Isolated clients:** a client only ever sees and acknowledges its own messages.
* **At-least-once delivery** with redelivery of unacknowledged messages, retry on reject, a limit on attempts,
  and **message expiry** (a stale "print this label" must not print hours later).
* **Message status:** the application can ask what became of a message (waiting, delivered, acknowledged with
  its result, rejected with its reason, failed, expired) without keeping its own list of jobs.
* **Replies and client events** come back as Messenger messages on the application's bus.
* **Stable wire names** (`#[AsRemoteMessage('print_labels')]`): clients never see PHP class names, and
  classes can be renamed without breaking clients.
* **Security through the host:** authentication is the application's firewall; voters decide who may own,
  consume from and send to a client. Optional admin approval of new clients.
* **Transactional:** a message dispatched in a database transaction is only sent if the transaction commits.
* **Events** for delivery, acknowledgement, rejection, failure, expiry and client registration.
* A web profiler panel and console commands (`remote-messenger:clients`, `remote-messenger:send`) for debugging.

## Requirements

* PHP 8.2 or higher
* Symfony 7.4 or higher (compatible with Symfony 8.0)
* `symfony/messenger`, `symfony/security-bundle`, `doctrine/orm` 3 and `doctrine/doctrine-bundle`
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
superclass can't declare itself. The id column has to be called `id`: the bundle's tables refer to it.
Because the owner is a relation, renaming a user keeps their clients. The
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

Register the bundle's mapping (or use `auto_mapping`) and create a migration as usual. Besides your client
table it creates `remote_messages`, which holds the messages and what became of them, and
`remote_received_messages`, the ids of the messages clients sent. Both refer to the client with
`ON DELETE CASCADE`, so deleting a user deletes their clients and messages too (on SQLite, only if the
application turns foreign keys on). The bundle's entities and your client entity must use the same entity manager.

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
      remote: 'remote-messenger://'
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

  # How often a message is delivered, after timeouts and rejects with a retry, before the bundle gives up on it
  max_attempts: 3

  # How long a message rejected with a retry waits before it is delivered again
  retry_delay_seconds: 5

  # How long finished messages can still be looked up, and repeated messages from clients are recognized
  keep_finished_seconds: 604800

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
The message is stored as the JSON the client will get, in the connection of your client entity: it takes part
in an open transaction, and dispatching doesn't flush your entities. A message that can't be serialized fails
here rather than at the client, and renaming its class later doesn't affect messages that are already waiting.

The envelope `dispatch()` returns carries a `TransportMessageIdStamp` with the message's id. The id stays the
same however often the message is delivered.

### Following a message

```php
$id = $bus->dispatch(new LocateBin(42), [new ToClientStamp($client)])->last(TransportMessageIdStamp::class)->getId();

// later, e.g. to show the job's status (MessageTrackerInterface $tracker)
$message = $tracker->find($id);          // or findRecent($client)
$message->getState();                    // MessageState::Queued, Delivered, Acknowledged, Rejected, Failed or Expired
$message->getResult();                   // what the client sent with its acknowledgement
$message->getReason();                   // why it rejected the message
```

| State | Meaning |
|---|---|
| `Queued` | waits for the client, for the first time or for a retry |
| `Delivered` | the client fetched it and hasn't answered yet |
| `Acknowledged` | the client did it |
| `Rejected` | the client rejected it for good |
| `Failed` | it was delivered `max_attempts` times without an answer |
| `Expired` | its lifetime ended before the client answered |

Nothing runs in the background: a message is marked as expired or failed when the client fetches or sends a
heartbeat, or when the application looks (`find()`, `findRecent()`, `countPending()`). So the state is always
right when you read it, even if the client has been offline for days. A message the client is working on
doesn't expire before its reservation ends, and if the client acknowledges a message after it expired or
failed, it becomes `Acknowledged`: the work was done.

Finished messages are deleted after `keep_finished_seconds`, with the client's next heartbeat.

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
need them simply don't declare them. `RemoteClientManagerInterface::findByKey($from->clientKey)` loads the
client that sent the message. To answer it, dispatch a message with `new ReplyToStamp($from->messageId)`.

Each message is handled once, even if the client repeats the request. The handler runs in the transaction that
remembers the message's id: if it throws, its database changes are undone and the client can repeat the request.
Route messages to an async transport if handling is slow.

### Knowing what happened

The bundle dispatches Symfony events the application can listen to:

| Event | When |
|---|---|
| `ClientRegisteredEvent`, `ClientUpdatedEvent` | a client registered or changed its name, capabilities or metadata |
| `MessageQueuedEvent` | the application queued a message for a client |
| `MessageFetchedEvent` | a client received a message (again on each redelivery) |
| `MessageAcknowledgedEvent` | the client acknowledged it |
| `MessageRejectedEvent` | the client rejected it, and whether it will be retried |
| `MessageFailedEvent` | it was delivered `max_attempts` times without an answer |
| `MessageReceivedEvent` | a client sent a message to the application and it was dispatched on the bus (not for a repeated one) |
| `MessageExpiredEvent` | it expired, or its client was deleted, before the client answered |

The message events carry the client and the `RemoteMessage` after the change (`MessageReceivedEvent`: the
envelope from the bus). They are dispatched in the
transaction that makes the change: if a listener throws, the change is undone and the client's next request
makes it again. A listener that writes to the same database therefore never misses an outcome. `MessageFailedEvent` and
`MessageExpiredEvent` come when somebody looks (see above), not at the moment the time runs out, and neither
comes if the client's row is deleted by the database (`ON DELETE CASCADE`).

### Managing clients

`RemoteClientManagerInterface` lists clients (per owner), tells whether one is online and how many messages wait
for it, approves, renames and deletes them. `rename()` gives the client a label of its own, which the client's
heartbeats don't overwrite; `getDisplayName()` returns the label or else the name the client gave itself.
Deleting a client deletes its messages.

### Debugging

* With the web profiler (`symfony/web-profiler-bundle`, usually in dev), a **Remote Messenger** panel shows per
  request which endpoint a client called and its answer (status and problem type), the messages queued for
  clients (type, client, id, expiry), what became of messages (fetched, acknowledged, rejected, failed, expired)
  and the messages clients sent to the application. Without the profiler the panel's collector isn't registered.
* `bin/console remote-messenger:clients` lists the clients with their state and pending messages;
  `bin/console remote-messenger:send <uuid> <type> '<json body>'` queues a message for a client.

## Wire protocol (v1)

Everything a client implementer needs is in this section. Machine-readable JSON Schemas and example exchanges
live in [`schema/`](schema/), and the test suite checks the server against them.

### Conventions

* Base URL: the application's prefix, e.g. `https://partdb.example.org/remote-messenger`.
* HTTPS, `Content-Type: application/json` on every request with a body; all state-changing requests are `POST`
  or `DELETE`.
* Authentication is whatever the application's firewall expects, typically `Authorization: Bearer <token>`.
* Each request carries `Remote-Messenger-Protocol: 1`. The server answers with the protocol versions it
  supports in the same header; a missing or unsupported version gets `400`. The path has no version.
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
| `DELETE /clients/{uuid}` | Unregister and delete its messages |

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
{"wait_seconds": 20, "max_messages": 10, "holding": []}
```

All fields are optional: `wait_seconds` defaults to 0 (answer at once), `max_messages` to 10 (at most 100).
The server answers as soon as at least one message is available, or after `wait_seconds` (capped by
`long_poll_max_seconds`) with an empty list. A fetch also counts as a heartbeat for the online state.

`holding` lists the ids of the messages the client is still working on (at most 1000). Their reservations are
renewed, and every other message it was given is delivered again at once instead of after
`redeliver_after_seconds`. So a client that restarted, or never got the answer to its last fetch, sends an
empty list and loses no time. A client that sends `holding` must make one fetch at a time. Without the field
nothing changes.

```json
{
  "messages": [
    {
      "id": "0197a3c2-7b1e-7c55-9d3a-5f0e6b8a4d21",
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
`expires_at` is `null` for a message that never expires. `reply_to` is the id of the client's message this one
answers, if any.

A fetched message is reserved for `redeliver_after_seconds`. Without an ack, reject or extend in that time it
is delivered again. `id` stays the same and `attempt` counts the deliveries, this one included. After
`max_attempts` deliveries the server gives up.

Delivery is **at least once**: a client must remember the ids it acknowledged or rejected for good, and when one
is delivered again (its answer got lost), repeat the answer instead of the work (for a printer: don't print the
same label twice). A client that keeps those ids on disk is safe across restarts too. After a reject with `retry: true` it
forgets the id, because it wants the message again. With an `attempt` above 1 and an id it doesn't know, the
client may have done the work before it crashed.

#### Acknowledge: `POST /clients/{uuid}/messages/{id}/ack`

```json
{"result": {"printed": 3}}
```

`result` is optional application data, stored with the message for the application. Answer `204`. An id the
client was never given, or that is finished and forgotten, also answers `204` and changes nothing, so a
repeated request is harmless and nothing leaks about other clients.

#### Reject: `POST /clients/{uuid}/messages/{id}/reject`

```json
{"reason": "Printer ql810 is out of labels", "retry": false}
```

Both fields are optional. `retry: true` delivers the message again after `retry_delay_seconds`, with the same
id, unless it was already delivered `max_attempts` times. `retry: false`, or no attempts left, ends it. Answer
`204`; a message the client isn't working on gets `404` (`message-not-found`).

#### Extend: `POST /clients/{uuid}/messages/{id}/extend`

No body. For long work: keeps the message reserved for another `redeliver_after_seconds` from now, without
acknowledging it; call it again before that runs out. Answer `204`, or `404` (`message-not-found`) if the
message is finished or waits for a retry.

#### Send to the application: `POST /clients/{uuid}/messages`

```json
{
  "id": "5b0c9a52-3f6e-4d0b-8a63-2f1f6f0f7c14",
  "type": "bin_located",
  "body": {"bin_id": 42, "found": true},
  "in_reply_to": "0197a3c2-7b1e-7c55-9d3a-5f0e6b8a4d21"
}
```

`id` is a UUID the client generates for each message. If it doesn't get an answer it repeats the request with
the same id: the application handles the message once.

Only types marked `inbound: true` are accepted (others get `422`, `unknown-message-type`); a body that doesn't
denormalize into the message class gets `422` (`invalid-body`). The message is dispatched on the
application's default bus with a `FromClientStamp`. `in_reply_to` is optional and becomes a `ReplyToStamp`; it
must be a message this client was given (`422`, `unknown-in-reply-to`, otherwise). Answer `202`.
The client must be approved (`409` otherwise).

#### Unregister: `DELETE /clients/{uuid}`

Answer `204`. The client's messages are deleted; those that weren't finished are reported as expired.

### Status codes

| Code | Problem type | Meaning for the client |
|---|---|---|
| `400` | `unsupported-protocol` | Send a `Remote-Messenger-Protocol` version the server supports |
| `401`, `403` | `unauthenticated`, `forbidden` | Check the token or permissions; don't retry in a loop |
| `404` | `client-not-found` | Unknown client: register again |
| `404` | `message-not-found` | Unknown message (on reject or extend): forget it |
| `409` | `client-not-approved` | The client isn't approved yet; keep sending heartbeats |
| `413` | `body-too-large`, `metadata-too-large` | Body or `metadata` too large |
| `422` | `invalid-body`, `invalid-client-uuid`, `unknown-message-type`, `unknown-in-reply-to` | Fix the request |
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
* **Isolation:** every change names the client, so acknowledging, rejecting, extending and replying only work with the
  client's own messages.
* **Content:** message bodies and results are stored in the application's database until
  `keep_finished_seconds` after the message is finished. Don't put
  secrets in them; send references the client can fetch with its own permissions.
* **Limits** on body and metadata size, long-poll time and messages per fetch (100); combine with
  `symfony/rate-limiter` for request rates.

## How it works

```mermaid
sequenceDiagram
    autonumber
    participant App as Application (request)
    participant DB as remote_messages
    participant Client as Remote client<br/>(behind NAT)

    Client->>App: PUT /clients/{uuid} (register, heartbeat)
    App->>DB: $bus->dispatch(msg, ToClientStamp)<br/>INSERT (queued)
    Client->>App: POST /fetch (long poll)
    App->>DB: reserve the client's messages (delivered)
    App-->>Client: messages
    Note over Client: handles the message,<br/>skips ids it already answered
    Client->>App: POST /messages/{id}/ack
    App->>DB: store the result (acknowledged)
    Client->>App: POST /messages (reply)
    Note over App: dispatched on the bus<br/>with a FromClientStamp
```

* The `remote-messenger://` transport is a send-only Messenger transport: it writes the message to
  `remote_messages`. No consumer process runs: the fetch endpoint reads the client's messages inside the
  client's request.
* **Why not Messenger's Doctrine transport?** It is made for workers. It doesn't count redeliveries after a timeout, gives
  a retried message a new id, keeps nothing about finished messages and stores PHP-serialized objects. A
  message to a remote client needs all four the other way round.
* The table is mapped as a read-only entity, for migrations and queries. The bundle writes it with single
  `UPDATE` statements that name the state they start from, so of two concurrent requests only one succeeds, without
  database-specific locks.
* Expiry and online state are checked when they're needed; nothing runs in the background.
  Long polling checks for messages once a second while it waits.

## Roadmap

* **v1:** the protocol above, message status, events, console commands and JSON Schemas (done in this
  draft), and the web profiler panel; still to do: a minimal reference client used in the tests, docs under
  `docs/`.
* **Later, optional:** waking waiting fetches with PostgreSQL `LISTEN/NOTIFY` instead of checking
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
