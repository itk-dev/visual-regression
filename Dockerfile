# The visual regression tooling, run by each project's visual:* tasks:
#
#   docker run --rm --init --ipc=host --platform linux/amd64 \
#     --network container:$(docker compose ps -q nginx) \
#     --user $(id -u):$(id -g) --volume $PWD:/project \
#     <image> release [X.Y.Z]
#
# The project is mounted at /project; the screenshots are written to its
# tests/visual/snapshots/. See README.md.

# Must match @playwright/test in snapshot/package.json (checked below): the
# browser and its rendering come from this image.
ARG PLAYWRIGHT_VERSION=1.65.2

FROM mcr.microsoft.com/playwright:v${PLAYWRIGHT_VERSION}-noble

ARG PLAYWRIGHT_VERSION

# The commit the image was built from, recorded in each manifest.json.
ARG VR_TOOLING=dev
ENV VR_TOOLING=${VR_TOOLING}

WORKDIR /tooling

# Dependencies first, so they're only reinstalled when they change.
COPY snapshot/package.json snapshot/package-lock.json ./
RUN npm ci --no-audit --no-fund --loglevel=error \
  && test "$(node -p 'require("@playwright/test/package.json").version')" = "$PLAYWRIGHT_VERSION"

COPY snapshot/ ./

# The tasks run the image as the developer's user, so it can write to the
# project. Each run writes its working files (the copied specs, the previous
# release's screenshots, the results) next to the tooling, so that user must
# be able to create them here; git must accept the mounted project whoever
# owns it; and HOME must be writable.
RUN chmod a+rwx /tooling \
  && git config --system --add safe.directory '*'
ENV HOME=/tmp NPM_CONFIG_UPDATE_NOTIFIER=false

WORKDIR /project
ENTRYPOINT ["/tooling/vr.sh"]
