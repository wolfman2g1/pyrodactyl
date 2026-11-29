#!/usr/bin/env bash
# Local-only candidate proof; never tag/push an image or call production.
set -euo pipefail
cd "$(dirname "$0")/../.."
[[ -z $(git status --porcelain) ]] || { echo 'Commit the rehearsal source first' >&2; exit 2; }
games_repo=${GAMES_REPO:-/home/ryan/code/jovian-games}
games_revision=17716465cb8133b273fe6da43630c98c44a1a4a3
revision=$(git rev-parse HEAD)
git merge-base --is-ancestor v5.0.6-php8.4.28 "$revision"
[[ $(git rev-parse v5.0.6-php8.4.28^{}) == cd184b428c5703fdc63bc5bfa714873158603882 ]] || exit 2
scratch=$(mktemp -d /tmp/panel-jovian-proof.XXXXXX)
remote_name=$(basename "$scratch")
options=(-o BatchMode=yes -o ForwardAgent=no -o StrictHostKeyChecking=yes -o ConnectTimeout=10 -o HostKeyAlias=docker3)
remote=ryan@docker3
finish() {
 status=$?;trap - EXIT
 if [[ -f $scratch/evidence-name ]]; then
  name=$(cat "$scratch/evidence-name")
  [[ $name == "$remote_name" ]] || exit 2
  mkdir -p docs/staging/jovian-1
  scp "${options[@]}" -r "$remote:/home/ryan/jovian-staging/$name/evidence/." docs/staging/jovian-1/ || status=1
  # Successful runs have already removed all stack state. Drop only this proof's source/logs/image.
  if [[ $status == 0 ]]; then
   ssh "${options[@]}" "$remote" python3 - "$name" "$revision" <<'PY'
from pathlib import Path
import shutil,subprocess,sys
name,revision=sys.argv[1:]
assert name.startswith('panel-jovian-proof.') and len(revision)==40
root=Path('/home/ryan/jovian-staging')
assert not(root/'src/.env').exists() and not(root/'state').exists()
subprocess.run(['sudo','-n','docker','image','rm','jovian-panel-proof:'+revision],check=True,stdout=subprocess.DEVNULL)
shutil.rmtree(root/name)
PY
  fi
 fi
 python3 - "$scratch" <<'PY'
from pathlib import Path
import shutil,sys
p=Path(sys.argv[1]);assert p.parent==Path('/tmp') and p.name.startswith('panel-jovian-proof.');shutil.rmtree(p)
PY
 exit "$status"
}
trap finish EXIT
git archive --format=tar.gz HEAD > "$scratch/panel.tar.gz"
# Runtime harness only; historical screenshots are not build inputs.
mapfile -d '' roots < <(git -C "$games_repo" ls-tree -z --name-only "$games_revision")
paths=();for path in "${roots[@]}"; do [[ $path == docs ]] || paths+=("$path");done
git -C "$games_repo" archive --format=tar.gz "$games_revision" -- "${paths[@]}" > "$scratch/games.tar.gz"
ssh "${options[@]}" "$remote" "mkdir -m 700 /home/ryan/$remote_name"
scp "${options[@]}" "$scratch/panel.tar.gz" "$scratch/games.tar.gz" "$remote:/home/ryan/$remote_name/"
set +e
ssh "${options[@]}" "$remote" bash -s -- "$remote_name" "$revision" <<'REMOTE' | tee "$scratch/run.log"
set -euo pipefail
name=$1;revision=$2
[[ $(hostname -s) == docker3 && $name == panel-jovian-proof.* && $revision =~ ^[0-9a-f]{40}$ ]] || exit 2
archives=/home/ryan/$name
trap 'python3 -c "import shutil;shutil.rmtree(\"$archives\",ignore_errors=True)"' EXIT
mkdir -p ~/jovian-staging
exec 9>~/jovian-staging/.staging.lock
flock -n 9 || { echo 'docker3 busy; no shared state changed';exit 75; }
[[ ! -f ~/jovian-staging/src/.env && ! -d ~/jovian-staging/state ]] || { echo 'retained state; handoff required';exit 75; }
[[ -z $(sudo -n docker ps -aq --filter label=com.docker.compose.project=jovian-staging) ]] || exit 75
python3 - <<'PY'
import shutil
assert shutil.disk_usage('/').free >= 4*1024**3,'DISK_HEADROOM_REQUIRED'
shutil.rmtree('/home/ryan/jovian-staging/src',ignore_errors=True)
PY
mkdir -p ~/jovian-staging/src ~/jovian-staging/"$name"
tar -xzf "$archives/games.tar.gz" -C ~/jovian-staging/src
tar -xzf "$archives/panel.tar.gz" -C ~/jovian-staging/"$name"
export STAGING_LOCK_HELD=1
bash ~/jovian-staging/"$name"/scripts/jovian-proof/host.sh /home/ryan/jovian-staging/"$name" "$revision"
REMOTE
status=${PIPESTATUS[0]}
set -e
if grep -qx "PROOF_EVIDENCE=$remote_name" "$scratch/run.log";then printf '%s' "$remote_name" > "$scratch/evidence-name";fi
exit "$status"
