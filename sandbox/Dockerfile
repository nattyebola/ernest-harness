# Sandbox for the agent's bash commands: PHP CLI (the server) + bubblewrap and an ordinary set of tools, no network
# client (no curl, no Composer).
# Runs under gVisor (runsc runtime, compose.yaml): its system calls never reach the host kernel.
# Exact version, same rule and same cost as the php image: no automatic security fixes, so
# upgrade on purpose (`docker compose build --pull sandbox`), then run SandboxServerTest.
FROM php:8.6.0-cli-alpine3.24

# GNU versions: busybox (the Alpine default) lacks options models expect. libarchive-tools (bsdtar): zip, tar, 7z,
# rar. poppler-utils: pdftotext. Those two parse files coming from outside: one reason the sandbox runs under gVisor.
# gawk: computations (sums, groupings) instead of figures copied by hand.
RUN apk add --no-cache coreutils grep findutils gawk libarchive-tools poppler-utils

# Bash jail (docs/architecture/sandbox.md): bubblewrap builds one jail per command, and the jail should feel
# like an ordinary Linux box so the model uses what it already knows: bash, GNU sed, diff, file, patch, jq,
# zip, 7z, column/prlimit (util-linux-misc), sqlite3, less, tzdata (TZ), python3.
RUN apk add --no-cache bubblewrap bash sed diffutils file patch jq zip 7zip tzdata util-linux-misc sqlite less python3

# Python packages: the usual code interpreter set, to read and make
# office documents and charts: tables (numpy, pandas), charts (matplotlib), Excel (openpyxl), PDF (pypdf to read and
# cut, reportlab to make), images (pillow), geometry (shapely), HTML/XML of the workspace (beautifulsoup4), a file's
# encoding (chardet), dates (dateutil). No network in the jail: what is here is all there is (the system prompt says so).
# About +230 MB. The jail needs 512 MB of address space per process to import them (Jail::$memoryBytes).
RUN apk add --no-cache py3-numpy py3-pandas py3-matplotlib py3-openpyxl py3-pypdf py3-pillow py3-shapely \
        py3-reportlab py3-beautifulsoup4 py3-chardet py3-dateutil py3-defusedxml
# odfpy (OpenDocument: .odt, .ods, and pandas' reader of .ods) is not packaged by Alpine: the only package from pip,
# version and SHA-256 pinned (sdist of PyPI), no dependency pulled (defusedxml comes from Alpine above), pip removed
# afterwards. Upgrade on purpose, like the image.
RUN apk add --no-cache --virtual .pip py3-pip py3-setuptools py3-wheel \
    && echo 'odfpy==1.4.1 --hash=sha256:db766a6e59c5103212f3cc92ec8dd50a0f3a02790233ed0b52148b70d3c438ec' > /tmp/requirements.txt \
    && pip install --no-cache-dir --no-deps --require-hashes --no-build-isolation --break-system-packages --root-user-action=ignore -r /tmp/requirements.txt \
    && rm /tmp/requirements.txt \
    && apk del .pip

# `wikipedia "Title"`: the harness fetches the article when a command starts with
# it; this script only answers the other uses, with how to write the call (the jail has no network).
COPY --chmod=755 bin/wikipedia /usr/local/bin/wikipedia

# Same UID/GID as the host: files written in workspace/ belong to the user, not to root.
ARG UID=1000
ARG GID=1000
# A named account (`whoami`, `id`, `ls -l` show "user", not a bare number); its home is the jail's working directory.
RUN addgroup -g "${GID}" user && adduser -D -H -u "${UID}" -G user -h /work -s /bin/bash -g user user
USER ${UID}:${GID}

WORKDIR /workspace
# One request holds a worker for a whole command: one per harness worker (4, debt X4), plus the healthcheck and a
# /session/stop.
ENV PHP_CLI_SERVER_WORKERS=6
EXPOSE 8080
CMD ["php", "-S", "0.0.0.0:8080", "-t", "/srv/sandbox", "/srv/sandbox/server.php"]
