#!/bin/sh
# Stops the container at start-up when nginx would have nowhere to forward /api to, instead of
# serving a site whose every API call fails.
[ -n "$API_UPSTREAM" ] || { echo "API_UPSTREAM is required (the backend origin nginx forwards /api to)." >&2; exit 1; }
