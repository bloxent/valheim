# The image for the pretended server of tests/game.py: it runs the start command the way the usual images do, and passes Ctrl+C on.
# docker build -t byteprint-valheim-test:1 tests
FROM byteprint-game:1
USER root
# The usual egg sends the log through "sed -uE", which the small sed here does not know: lines are passed on one by one instead.
RUN rm /bin/sed && printf '#!/bin/sh\nif [ "$1" = -uE ]; then while IFS= read -r line; do printf "%%s\\n" "$line" | /bin/busybox sed -E "$2"; done; else exec /bin/busybox sed "$@"; fi\n' > /bin/sed && chmod 755 /bin/sed
USER container
CMD ["bash", "-c", "cd /home/container; rm -f /tmp/game.pid; START=$(echo \"${STARTUP}\" | sed -e 's/{{/${/g' -e 's/}}/}/g'); trap 'kill -INT $(cat /tmp/game.pid)' INT TERM; eval \"${START}\" & P=$!; wait $P; wait $P; exit 0"]
