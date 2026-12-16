#!/bin/bash

set -x  # make sure each command is printed in the terminal
echo "Post installation de l'installation/mise à jour des dépendances Luna"

BASEDIR=$( cd "$( dirname "${BASH_SOURCE[0]}" )" && pwd )

cd $BASEDIR
# The Debian 13 image drives the ring through /usr/libexec/luna-control.
if [ ! -x /usr/libexec/luna-control ]; then
	cd dsled
	sudo make
else
	sh "$BASEDIR/security-updates.sh" --install
fi
