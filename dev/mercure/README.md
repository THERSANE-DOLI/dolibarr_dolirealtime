# Mercure hubs for the mode « Instant »

The mode « Instant » of the module Real time needs a push service beside Dolibarr. This folder runs
[Mercure](https://mercure.rocks) hubs in **one container for one or several Dolibarr**, one hub per Dolibarr
(« customer »), each with its own keys.

## Why one hub per customer

Events carry numbers only (user, conversation, card), never a content. Still, customers are kept apart by the keys:

- one hub with one shared key would let any Dolibarr sign a token for the topics of another one;
- several keys on one hub do not help: Mercure does not bind a key to a prefix of topics.

So each customer gets **its own hub**: its own site name, its own keys, its own memory. A token signed for one hub is
refused by the others (other keys, other audience). This is checked by `test/phpunit/DoliRealtimeMercureTest.php`.

## Start

```shell
dev/mercure/hub.sh start                     # the container, on 127.0.0.1:3001 (MERCURE_PORT)
dev/mercure/hub.sh add acme rt-acme.example.com https://erp.acme.example
dev/mercure/hub.sh list
dev/mercure/hub.sh remove acme               # the other customers go on, his Dolibarr falls back to « Fast »
```

`add` prints the settings to type in **Setup > Modules > Real time > Push service** of that Dolibarr only (address,
trusted issuer, two random keys shown once). Then click **Test**, then choose the mode « Instant ».

- One Dolibarr alone is one customer: the same commands.
- Keys live in `~/.dolirealtime-mercure/tenants/<name>.caddy` (mode 600; `MERCURE_TENANTS` to choose another folder),
  never in the folder of the module: the web server of Dolibarr may serve it. `hub.sh` refuses a folder inside
  Dolibarr. The folder `dev/mercure/` can be copied alone to the server of the hub.
- Before 1.3.7 the keys were in `dev/mercure/tenants/`: `hub.sh` stops and gives the command to move them.
- Local development: `*.localhost` names need no DNS (`hub.sh add dev dev.localhost http://localhost`, address of the
  hub `http://dev.localhost:3001/.well-known/mercure`).

## In production

- A proxy with TLS in front, one name per customer: `nginx.conf.example` (a wildcard certificate is the simplest).
- The address for the browsers is https. Dolibarr publishes to the same address, or to
  `http://<name>:3001/.well-known/mercure` when it runs on the same server and the name points to 127.0.0.1.
- Without Docker: `mercure.service` (same Caddyfile, same `hub.sh` with `MERCURE_TENANTS` and `MERCURE_RELOAD`).

## Limits

- Neighbours: a very busy customer slows the others (open connections, memory). Watch the load and move a big
  customer to a container of its own: only the address and the keys change in his Dolibarr.
- If the container stops, every Dolibarr goes back to the mode « Fast » by itself, nothing is lost (the journal is
  the reference). Short-lived events (« is writing ») are lost meanwhile.
- After a failure, a Dolibarr stops trying the hub for 30 seconds (its pages never wait for it); events of that
  moment come by the catch-up of the browsers, within a minute.
- The operator of the server sees numbers and times of the events, never a content: to be written in the hosting
  contract.
