#!/bin/sh
# The database client in the db container, whatever the image: the scripts call "mariadb",
# which the mysql images do not have.
if [ -x /usr/bin/mariadb ]; then
	exec /usr/bin/mariadb "$@"
fi
exec mysql "$@"
