#!/usr/bin/env bash

docker rm -f apache 2>/dev/null > /dev/null

docker run -d --name apache -v $2:/var/www/html -v /tmp/shared:/shared --dns $1 --hostname httpd.domain.test icewind1991/samba-krb-test-apache 1>&2
APACHE_IP=$(docker inspect apache --format '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}')

# add the dns record for apache
# the DC can report itself healthy before its DNS server answers, so retry
for attempt in 1 2 3 4 5 6; do
  docker exec dc samba-tool dns add krb.domain.test domain.test httpd A $APACHE_IP -U administrator --password=passwOrd1 1>&2 && break
  if [ $attempt -eq 6 ]; then
    exit 1
  fi
  sleep 10
done

echo $APACHE_IP
