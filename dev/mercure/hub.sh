#!/bin/sh
# Mercure hubs of the real time service of Dolibarr, one per customer, in one container (docker-compose.yml).
#
#   dev/mercure/hub.sh add <name> <hub host> <Dolibarr address>   new customer: own keys, shown once
#   dev/mercure/hub.sh remove <name>                              customer removed, the others go on
#   dev/mercure/hub.sh list                                       customers and their hub address
#   dev/mercure/hub.sh start | stop | reload
#
# Example: dev/mercure/hub.sh add acme rt-acme.example.com https://erp.acme.example
#   <hub host>: the name the browsers of this customer use (one per customer, served by the proxy in front);
#   <Dolibarr address>: scheme + host of his Dolibarr (allowed to read the stream, trusted issuer of the tokens).
# A single Dolibarr is a single customer. Keys are random, written in <name>.caddy of MERCURE_TENANTS (readable by
# you only), never known in advance; they are typed in Setup > Modules > Real time > Push service of that Dolibarr.
# MERCURE_TENANTS (~/.dolirealtime-mercure/tenants): never in the folder of the module, which the web server of
# Dolibarr may serve; refused under a folder of Dolibarr. Environment: MERCURE_PORT (3001), MERCURE_CONTAINER
# (dolirealtime-mercure). Without Docker (mercure.service):
# MERCURE_TENANTS=/etc/caddy/tenants MERCURE_RELOAD="systemctl reload mercure" dev/mercure/hub.sh add ...
TENANTS=${MERCURE_TENANTS:-$HOME/.dolirealtime-mercure/tenants}
case "$TENANTS" in
	/*) ;;
	*) TENANTS=$(pwd)/$TENANTS ;;
esac
SELF=$(basename "$0")
cd "$(dirname "$0")" || exit 1
CONTAINER=${MERCURE_CONTAINER:-dolirealtime-mercure}
PORT=${MERCURE_PORT:-3001}
# Keys out of reach of the web server: no folder of Dolibarr above them (a main.inc.php, a conf/conf.php)
d=$TENANTS
while [ "$d" != "/" ] && [ -n "$d" ]; do
	if [ -e "$d/main.inc.php" ] || [ -e "$d/conf/conf.php" ]; then
		echo "MERCURE_TENANTS is inside the folder of Dolibarr ($d), which the web server may serve: choose a folder out of it" >&2
		exit 1
	fi
	d=$(dirname "$d")
done
umask 077
mkdir -p "$TENANTS"
umask 022
# Read by docker-compose.yml (volume of the keys)
export MERCURE_TENANTS="$TENANTS"
# Before 1.3.7 the keys were in tenants/ of this folder: to be moved by hand (never served by the web server)
if ls tenants/*.caddy >/dev/null 2>&1; then
	echo "Keys found in $(pwd)/tenants, inside the module: move them out, then start again:" >&2
	echo "  mv $(pwd)/tenants/*.caddy $TENANTS/ && rmdir $(pwd)/tenants && $0 start" >&2
	exit 1
fi

reload() {
	if [ -n "$MERCURE_RELOAD" ]; then
		sh -c "$MERCURE_RELOAD" || return 1
	elif docker ps --format '{{.Names}}' | grep -qx "$CONTAINER"; then
		docker exec "$CONTAINER" caddy reload --config /etc/caddy/Caddyfile --adapter caddyfile || return 1
	fi
}
key() {
	head -c 48 /dev/urandom | base64 | tr -d '/+=\n' | cut -c1-48
}

case "$1" in
	start)
		docker compose up -d
		echo "Mercure hubs: http://127.0.0.1:$PORT (one name per customer, see « list »)"
		;;
	stop)
		docker compose down
		;;
	reload)
		reload
		;;
	list)
		for f in "$TENANTS"/*.caddy; do
			[ -e "$f" ] || continue
			n=$(basename "$f" .caddy)
			h=$(sed -n 's/^http:\/\/\([^ ]*\) {$/\1/p' "$f")
			echo "$n	https://$h/.well-known/mercure	(on this server: http://$h:$PORT/.well-known/mercure)"
		done
		;;
	add)
		NAME=$2
		HOST=$3
		ORIGIN=$4
		if ! echo "$NAME" | grep -Eq '^[a-z0-9][a-z0-9-]{0,40}$' || ! echo "$HOST" | grep -Eq '^[a-z0-9.-]{1,200}$' || ! echo "$ORIGIN" | grep -Eq '^https?://[A-Za-z0-9.:-]{1,200}$'; then
			echo "Usage: $0 add <name a-z0-9-> <hub host> <Dolibarr address https://...>" >&2
			exit 1
		fi
		if [ -e "$TENANTS/$NAME.caddy" ]; then
			echo "Customer $NAME exists already (remove it first to change its keys)" >&2
			exit 1
		fi
		if grep -lq "^http://$HOST {" "$TENANTS"/*.caddy 2>/dev/null; then
			echo "The host $HOST is used by another customer" >&2
			exit 1
		fi
		PUB=$(key)
		SUB=$(key)
		umask 077
		cat > "$TENANTS/$NAME.caddy" <<CADDY
# Customer $NAME: its own hub, its own keys (hub.sh add, $(date +%F))
http://$HOST {
	mercure {
		# Several hubs in one configuration: each one has a name
		name $NAME
		issuer $ORIGIN {
			publisher {
				jwt $PUB HS256
			}
			subscriber {
				jwt $SUB HS256
			}
		}
		cors_origins $ORIGIN
		# No history: Dolibarr catches up by its journal
		transport local
	}
	respond "Not Found" 404
}
CADDY
		# Readable by the container (root) and by you only
		chmod 600 "$TENANTS/$NAME.caddy"
		if ! reload; then
			# Refused by the hub: nothing changed for the other customers
			rm -f "$TENANTS/$NAME.caddy"
			echo "Customer $NAME not added: the hub refused the configuration (see above)" >&2
			exit 1
		fi
		echo "Customer $NAME added. Settings of Setup > Modules > Real time > Push service, in his Dolibarr only:"
		echo "  Address of the hub for the browsers: https://$HOST/.well-known/mercure"
		echo "  Address of the hub for the server:   empty (the same), or http://$HOST:$PORT/.well-known/mercure when Dolibarr runs on this server and $HOST points to 127.0.0.1 in its /etc/hosts"
		echo "  Trusted issuer:                       $ORIGIN"
		echo "  Key of the publishers:                $PUB"
		echo "  Key of the subscribers:               $SUB"
		;;
	remove)
		if [ -z "$2" ] || [ ! -e "$TENANTS/$2.caddy" ]; then
			echo "Unknown customer: $2" >&2
			exit 1
		fi
		rm -f "$TENANTS/$2.caddy"
		reload
		echo "Customer $2 removed: his Dolibarr goes back to the mode Fast by itself."
		;;
	*)
		sed -n '2,17p' "$SELF" | sed 's/^# \{0,1\}//'
		exit 1
		;;
esac
