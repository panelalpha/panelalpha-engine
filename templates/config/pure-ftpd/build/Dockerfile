FROM alpine:3

ARG VERSION
ARG SHA256

ENV PUBLIC_HOST=localhost \
    MIN_PASV_PORT=30000 \
    MAX_PASV_PORT=30009 \
    UID=1000 \
    GID=1000

COPY rootfs /
# Upstream moves a release from releases/ to releases/obsolete/ once a newer
# one ships, so the pinned VERSION is fetched from whichever holds it. Either
# mirror path must serve the exact tarball pinned by SHA256 (checked against
# upstream's minisign signature when it was pinned).
RUN set -ex && \
    apk upgrade --no-cache && \
    apk add --no-cache \
        --virtual .build-deps \
        build-base \
        curl \
        openssl-dev \
        tar && \
    cd /tmp && \
    { curl --proto '=https' -fsSL -o pure-ftpd.tar.gz https://download.pureftpd.org/pub/pure-ftpd/releases/pure-ftpd-$VERSION.tar.gz || \
      curl --proto '=https' -fsSL -o pure-ftpd.tar.gz https://download.pureftpd.org/pub/pure-ftpd/releases/obsolete/pure-ftpd-$VERSION.tar.gz; } && \
    test -n "$SHA256" && \
    echo "$SHA256  pure-ftpd.tar.gz" | sha256sum -c - && \
    tar xzf pure-ftpd.tar.gz --strip 1 && \
    patch -p1 src/ftpd.c minimal.patch && \
    patch -p1 src/ftpd.c skip_no_anonymous_login_reply.patch && \
    patch -p1 src/ftpd.c chroot_project_home.patch && \
    ./configure \
        --prefix=/usr \
        --sysconfdir=/etc/pureftpd \
        --without-humor \
        --with-minimal \
        --with-throttling \
        --with-puredb \
        --with-peruserlimits \
        --with-ratios \
        --with-quotas \
        --with-cookie \
        --with-tls && \
    make install-strip && \
    runDeps="$( \
        scanelf --needed --nobanner /usr/sbin/pure-* /usr/bin/pure-* \
            | awk '{ gsub(/,/, "\nso:", $2); print "so:" $2 }' \
            | xargs -r apk info --installed \
            | sort -u \
    )" && \
    apk add --no-cache --virtual .run-deps $runDeps && \
    cd / && rm -rf /tmp/* && \
    apk del .build-deps

VOLUME /home/ftpuser /etc/pureftpd

EXPOSE 21 $MIN_PASV_PORT-$MAX_PASV_PORT

ENTRYPOINT ["/usr/bin/entrypoint.sh"]

CMD /usr/sbin/pure-ftpd \
        -P $PUBLIC_HOST \
        -p $MIN_PASV_PORT:$MAX_PASV_PORT \
        -l puredb:/etc/pureftpd/pureftpd.pdb \
        -F /cookie.txt \
        -E \
        -j \
        -R

ARG PANELALPHA_SOURCES=
LABEL panelalpha.sources.sha256=$PANELALPHA_SOURCES
