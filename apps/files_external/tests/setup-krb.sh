#!/bin/bash

function getContainerHealth {
  docker inspect --format "{{.State.Health.Status}}" $1
}

function waitContainer {
  while STATUS=$(getContainerHealth $1); [ $STATUS != "healthy" ]; do
    if [ $STATUS == "unhealthy" ]; then
      echo "Failed!"
      exit -1
    fi
    printf .
    lf=$'\n'
    sleep 1
  done
  printf "$lf"
}

mkdir /tmp/shared

# start the dc
# the DC is the DNS server of its domain: use it, the runner's resolver can time out on its names
docker run -dit --name dc -v /tmp/shared:/shared --hostname krb.domain.test --cap-add SYS_ADMIN --dns 127.0.0.1 icewind1991/samba-krb-test-dc
DC_IP=$(docker inspect dc --format '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}')

waitContainer dc

# start apache
docker run -d --name apache -v $PWD:/var/www/html -v /tmp/shared:/shared --dns $DC_IP --hostname httpd.domain.test icewind1991/samba-krb-test-apache:8.0
APACHE_IP=$(docker inspect apache --format '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}')

# add the dns record for apache
# the DC can report itself healthy before its DNS server answers, so retry
for attempt in 1 2 3 4 5 6; do
  docker exec dc samba-tool dns add krb.domain.test domain.test httpd A $APACHE_IP -U administrator --password=passwOrd1 && break
  if [ $attempt -eq 6 ]; then
    exit 1
  fi
  sleep 10
done
