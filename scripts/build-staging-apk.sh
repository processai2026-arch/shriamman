#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/.." && pwd)"
FRONTEND_DIR="$REPO_ROOT/frontend"
ANDROID_DIR="$FRONTEND_DIR/android"
OUTPUT_DIR="$REPO_ROOT/builds"
OUTPUT_APK="$OUTPUT_DIR/amman-agent-staging.apk"
STAGING_API_URL="https://dallmill-test.kynetropo.com/api"
STAGING_LIVE_URL="https://dallmill-test.kynetropo.com/agent"

if [[ -z "${ANDROID_HOME:-}" ]]; then
  if [[ -n "${ANDROID_SDK_ROOT:-}" ]]; then
    export ANDROID_HOME="$ANDROID_SDK_ROOT"
  else
    export ANDROID_HOME="$HOME/Android/Sdk"
  fi
fi
export ANDROID_SDK_ROOT="${ANDROID_SDK_ROOT:-$ANDROID_HOME}"

if [[ -z "${JAVA_HOME:-}" ]]; then
  if [[ -d "/usr/lib/jvm/java-21-openjdk-amd64" ]]; then
    export JAVA_HOME="/usr/lib/jvm/java-21-openjdk-amd64"
  elif command -v javac >/dev/null 2>&1; then
    export JAVA_HOME="$(dirname "$(dirname "$(readlink -f "$(command -v javac)")")")"
  fi
fi
if [[ -n "${JAVA_HOME:-}" && -d "$JAVA_HOME/bin" ]]; then
  export PATH="$JAVA_HOME/bin:$PATH"
fi

if [[ ! -d "$ANDROID_HOME" && ! -f "$ANDROID_DIR/local.properties" ]]; then
  echo "Error: Android SDK not found at ANDROID_HOME=$ANDROID_HOME" >&2
  echo "Install the Android SDK at \$HOME/Android/Sdk or export ANDROID_HOME before running." >&2
  exit 1
fi

NEEDS_DIST_RESTORE=0

cleanup() {
  local exit_code=$?
  if [[ "$NEEDS_DIST_RESTORE" -eq 1 ]]; then
    echo "Restoring clean default frontend/dist build..."
    if ! (
      cd "$FRONTEND_DIR"
      env -u VITE_API_URL -u VITE_APP_MODE -u CAP_APP_ENV npm run build
    ); then
      echo "Warning: failed to restore clean default frontend/dist build." >&2
      if [[ "$exit_code" -eq 0 ]]; then
        exit_code=1
      fi
    fi
  fi
  exit "$exit_code"
}

trap 'exit 130' INT
trap 'exit 143' TERM
trap cleanup EXIT

echo "Building staging Live Web APK (live URL=$STAGING_LIVE_URL, fallback API=$STAGING_API_URL)..."
NEEDS_DIST_RESTORE=1
(
  cd "$FRONTEND_DIR"
  VITE_API_URL="$STAGING_API_URL" VITE_APP_MODE="mobile-agent" npm run build
  CAP_APP_ENV="staging" CAP_SERVER_URL="$STAGING_LIVE_URL" npx cap sync android
)

echo "Assembling staging debug APK (com.kynetropo.amman.staging / Amman Agent Test)..."
(
  cd "$ANDROID_DIR"
  if [[ -x ./gradlew ]]; then
    ./gradlew assembleDebug -PappIdSuffix=.staging -PappLabel="Amman Agent Test"
  else
    sh ./gradlew assembleDebug -PappIdSuffix=.staging -PappLabel="Amman Agent Test"
  fi
)

APK_SOURCE="$ANDROID_DIR/app/build/outputs/apk/debug/app-debug.apk"
if [[ ! -f "$APK_SOURCE" ]]; then
  echo "Error: expected APK not found at $APK_SOURCE" >&2
  exit 1
fi

mkdir -p "$OUTPUT_DIR"
cp -f "$APK_SOURCE" "$OUTPUT_APK"

echo "Staging APK ready: $OUTPUT_APK"
ls -lh "$OUTPUT_APK"
if command -v sha256sum >/dev/null 2>&1; then
  sha256sum "$OUTPUT_APK"
else
  shasum -a 256 "$OUTPUT_APK"
fi
