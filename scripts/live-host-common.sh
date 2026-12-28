# Sourced by scripts/install-live-host.sh and scripts/verify-live-host.sh.

LIVE_CHROMIUM_REVISION="1248"
LIVE_CHROMIUM_VERSION="156.0.8078.4"
LIVE_CHROMIUM_URL="https://storage.googleapis.com/chrome-for-testing-public/$LIVE_CHROMIUM_VERSION/linux64/chrome-linux64.zip"
LIVE_CHROMIUM_ARCHIVE_SHA256="43fd31766c7533a02dda2ded5ad50c2f861cd5400be7509c0abad71129f79d79"
LIVE_CHROMIUM_TREE_SHA256="dd6c96bd12601809412b1e8a583fca320201a27f64ab2f177bc955965f3b64b5"

LIVE_ROOT="${LIVE_HOST_ROOT:-}"
LIVE_CHROMIUM_HOME="/opt/edugames-live"
LIVE_CHROMIUM_DIR="$LIVE_CHROMIUM_HOME/chromium-$LIVE_CHROMIUM_REVISION"
LIVE_COMMITTED_UNIT="deploy/systemd/edugames-live.service"
LIVE_PAGE_HOSTS="cdn.edugames.uz"
LIVE_CPU_LINES=(CPUQuota=300% CPUQuotaPeriodSec=1s)
LIVE_CPU_MAX="3000000 1000000"
LIVE_USER_SOUND_UNITS=(pulseaudio.service pulseaudio.socket)
LIVE_SOUND_MODULES=(module-null-sink module-native-protocol-unix)
LIVE_RELEASE_FILES=(
    node_modules/dotenv/package.json
    realtime/live-supervisor.cjs
    realtime/live/supervisor.cjs
    realtime/lib/live-signing.cjs
    realtime/live/stage/frame-code.js
    realtime/live/stage/room-strip.js
    realtime/live/sound/audio.mp3
    realtime/live/sound/start.mp3
    realtime/live/sound/right.mp3
    realtime/live/sound/wrong.mp3
    realtime/live/sound/winner.mp3
    realtime/live/waiting/en.png
    realtime/live/waiting/uz.png
    realtime/live/waiting/ru.png
    realtime/live/waiting/de.png
    realtime/live/waiting/es.png
    realtime/lib/math-questions.cjs
    realtime/live/show/bots.cjs
    realtime/live/show/calculations.cjs
    realtime/live/show/characters.json
    realtime/live/show/index.cjs
    realtime/live/show/library.cjs
    realtime/live/show/match.cjs
    realtime/live/show/programme.cjs
    realtime/live/show/questions.cjs
    realtime/live/show/random.cjs
    realtime/live/show/scenes.cjs
    realtime/live/show/timeline.cjs
    realtime/live/show/tournament.cjs
    realtime/live/show/questions/en.json
    realtime/live/show/questions/uz.json
    realtime/live/show/questions/ru.json
    realtime/live/show/questions/de.json
    realtime/live/show/questions/es.json
    realtime/live/stage/show/art/counter-head.webp
    realtime/live/stage/show/art/counter.webp
    realtime/live/stage/show/art/hasty-head.webp
    realtime/live/stage/show/art/hasty.webp
    realtime/live/stage/show/art/lucky-head.webp
    realtime/live/stage/show/art/lucky.webp
    realtime/live/stage/show/art/qr-de.svg
    realtime/live/stage/show/art/qr-en.svg
    realtime/live/stage/show/art/qr-es.svg
    realtime/live/stage/show/art/qr-ru.svg
    realtime/live/stage/show/art/qr-uz.svg
    realtime/live/stage/show/art/sage-head.webp
    realtime/live/stage/show/art/sage.webp
    realtime/live/stage/show/art/steady-head.webp
    realtime/live/stage/show/art/steady.webp
    realtime/live/stage/show/art/stubborn-head.webp
    realtime/live/stage/show/art/stubborn.webp
    realtime/live/stage/show/art/studio.svg
    realtime/live/stage/show/art/swift-head.webp
    realtime/live/stage/show/art/swift.webp
    realtime/live/stage/show/art/wall-left.svg
    realtime/live/stage/show/art/wall-right.svg
    realtime/live/stage/show/art/watcher-head.webp
    realtime/live/stage/show/art/watcher.webp
    realtime/live/stage/show/index.html
    realtime/live/stage/show/scene-closing.js
    realtime/live/stage/show/scene-match.js
    realtime/live/stage/show/scene-opening.js
    realtime/live/stage/show/scene-table.js
    realtime/live/stage/show/show-parts.js
    realtime/live/stage/show/show-state.js
    realtime/live/stage/show/show-view.js
    realtime/live/stage/show/show.css
    realtime/live/stage/show/show.js
    realtime/live/stage/show/words/de.json
    realtime/live/stage/show/words/en.json
    realtime/live/stage/show/words/es.json
    realtime/live/stage/show/words/ru.json
    realtime/live/stage/show/words/uz.json
)

live_site() {
    case "$1" in
        edugames.uz)
            LIVE_USER="edugames-live"
            LIVE_OTHER_USER="lara-edugames-live"
            LIVE_APP_BASE="/www/wwwroot/edugames"
            LIVE_APP_URL="https://edugames.uz"
            LIVE_STAGE_PORT=3400
            LIVE_CONTROL_PORT=3401
            LIVE_GAME_PORT=3100
            LIVE_DISPLAY=":97"
            ;;
        lara.edugames.uz)
            LIVE_USER="lara-edugames-live"
            LIVE_OTHER_USER="edugames-live"
            LIVE_APP_BASE="/www/wwwroot/lara-edugames"
            LIVE_APP_URL="https://lara.edugames.uz"
            LIVE_STAGE_PORT=3410
            LIVE_CONTROL_PORT=3411
            LIVE_GAME_PORT=3110
            LIVE_DISPLAY=":98"
            ;;
        *) return 1 ;;
    esac
    LIVE_UNIT="$LIVE_USER.service"
    LIVE_UNIT_FILE="$LIVE_ROOT/etc/systemd/system/$LIVE_UNIT"
    LIVE_ENV_FILE="$LIVE_ROOT/etc/$LIVE_USER.env"
    LIVE_OTHER_ENV_FILE="$LIVE_ROOT/etc/$LIVE_OTHER_USER.env"
}

live_render_unit() {
    if [ "$LIVE_USER" = edugames-live ]; then
        cat "$1"
        return
    fi
    sed -e '/^#/d' \
        -e "s|edugames-live|$LIVE_USER|g" \
        -e "s|/opt/$LIVE_USER|$LIVE_CHROMIUM_HOME|g" \
        -e "s|/www/wwwroot/edugames/|$LIVE_APP_BASE/|g" \
        -e 's|edugames.uz (production)|lara.edugames.uz (staging)|' "$1" | sed '/./,$!d'
}

live_missing_cpu_lines() {
    local line
    for line in "${LIVE_CPU_LINES[@]}"; do
        [ "$(grep "^${line%%=*}=" "$1" 2>/dev/null)" = "$line" ] || echo "$line"
    done
}

live_managed_env() {
    cat <<ENV
LIVE_APP_URL=$LIVE_APP_URL
LIVE_STAGE_PORT=$LIVE_STAGE_PORT
LIVE_CONTROL_PORT=$LIVE_CONTROL_PORT
LIVE_DISPLAY=$LIVE_DISPLAY
LIVE_CHROMIUM_PATH=$LIVE_CHROMIUM_DIR/chrome
LIVE_GAME_PORT=$LIVE_GAME_PORT
LIVE_PAGE_HOSTS=$LIVE_PAGE_HOSTS
ENV
}

live_foreign_lines() {
    awk '
        /^[[:space:]]*(#|$)/ { next }
        /^LIVE_(BROADCAST_SECRET|APP_URL|STAGE_PORT|CONTROL_PORT|DISPLAY|CHROMIUM_PATH|GAME_PORT|PAGE_HOSTS)=/ { next }
        match($0, /^[A-Z][A-Z0-9_]*=/) { print substr($0, 1, RLENGTH - 1); next }
        { print "line " NR }
    ' "$1"
}

live_stale_lines() {
    local line
    while IFS= read -r line; do
        [ "$(grep -c "^${line%%=*}=" "$1")" = 1 ] && grep -qxF -- "$line" "$1" || printf '%s\n' "${line%%=*}"
    done < <(live_managed_env)
}

live_secret_ready() {
    awk '
        /^LIVE_BROADCAST_SECRET=/ {
            count++
            value = substr($0, index($0, "=") + 1)
            gsub(/^[[:space:]"\047]+|[[:space:]"\047]+$/, "", value)
        }
        END { exit !(count == 1 && length(value) >= 32) }
    ' "$1"
}

live_secret_digest() {
    awk '
        /^LIVE_BROADCAST_SECRET=/ {
            value = substr($0, index($0, "=") + 1)
            gsub(/^[[:space:]"\047]+|[[:space:]"\047]+$/, "", value)
        }
        END { if (value == "") exit 1; printf "%s", value }
    ' "$1" | sha256sum | cut -d' ' -f1
    return "${PIPESTATUS[0]}"
}

live_tree_sha256() {
    (cd "$1" && find . -type f -print0 | LC_ALL=C sort -z | xargs -0 -r sha256sum) | sha256sum | cut -d' ' -f1
}

live_unsafe_entries() {
    find "$1" \( -type l -o ! -user root -o -perm /022 -o -perm /6000 -o ! -type f ! -type d \) -print
}

live_missing_tools() {
    local tool module
    for tool in "$@"; do
        command -v "$tool" >/dev/null 2>&1 || echo "$tool"
    done
    for module in "${LIVE_SOUND_MODULES[@]}"; do
        compgen -G "$LIVE_ROOT/usr/lib/pulse-*/modules/$module.so" >/dev/null || echo "$module"
    done
}

live_user_sound_off() {
    local unit
    for unit in "${LIVE_USER_SOUND_UNITS[@]}"; do
        [ "$(systemctl --global is-enabled "$unit" 2>/dev/null)" = masked ] || return 1
    done
}

live_missing_libraries() {
    ldd "$1" 2>/dev/null | awk '/not found/ { print $1 }'
}

live_user_problem() {
    local entry
    entry="$(getent passwd "$LIVE_USER")" || { echo "does not exist"; return; }
    case "${entry##*:}" in
        */nologin|*/false) ;;
        *) echo "has the login shell ${entry##*:}"; return ;;
    esac
    [ "$(id -Gn "$LIVE_USER")" = "$LIVE_USER" ] || echo "is in groups other than its own: $(id -Gn "$LIVE_USER")"
}
