# The visual regression tooling. Projects run it as a compose service (see
# examples/docker-compose.visual.yml) from their visual:release task:
#
#   docker compose run --rm visual-regression release [X.Y.Z]
#
# The project is mounted at /project; the screenshots are written to its
# tests/visual/snapshots/. The site is screenshotted at http://nginx:8080 on
# the project's app network. See README.md.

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

# Projects run the image as ${COMPOSE_USER:-deploy}, like their phpfpm
# service, so the files it writes in the project are theirs. "deploy" has
# uid 1000, as in the itkdev images (here it shares it with "ubuntu").
# Each run writes its working files (the copied specs, the previous release's
# screenshots, the results) next to the tooling, so any user must be able to
# create them here; git must accept the mounted project whoever owns it; and
# HOME must be writable.
RUN useradd --non-unique --uid 1000 --gid 1000 --no-create-home deploy \
  && chmod a+rwx /tooling \
  && git config --system --add safe.directory '*'
ENV HOME=/tmp NPM_CONFIG_UPDATE_NOTIFIER=false

WORKDIR /project
ENTRYPOINT ["/tooling/vr.sh"]
