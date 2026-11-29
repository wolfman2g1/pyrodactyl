#!/usr/bin/env bash
set -euo pipefail
[[ $(hostname -s) == docker3 && $STAGING_LOCK_HELD == 1 ]] || exit 2
candidate_root=$1
source_revision=$2
games_revision=17716465cb8133b273fe6da43630c98c44a1a4a3
[[ $candidate_root == /home/ryan/jovian-staging/panel-jovian-proof.* && $source_revision =~ ^[0-9a-f]{40}$ ]] || exit 2
cd /home/ryan/jovian-staging/src
umask 077
private=$candidate_root/private
evidence=$candidate_root/evidence
mkdir -m 700 "$private" "$evidence"
export STAGING_COMPOSE_OVERRIDE=$private/override.yml
image=jovian-panel-proof:$source_revision
python3 - "$private" "$image" <<'PY'
from pathlib import Path
import sys
p=Path(sys.argv[1]);source=Path('scripts/staging/hydrodactyl-db.override.yml').read_text()
needle='  panel:\n';assert source.count(needle)==1
source=source.replace(needle,needle+'    image: '+sys.argv[2]+'\n    volumes:\n      - "'+str(p/'security.ini')+':/usr/local/etc/php/conf.d/zz-jovian-security.ini:ro"\n')
needle='volumes:\n  panel-db:\n';assert source.count(needle)==1
source=source.replace(needle,'  elytra:\n    volumes:\n      - ${STAGING_ROOT}/elytra/repositories:/var/lib/pterodactyl\n'+needle)
(p/'override.yml').write_text(source)
(p/'security.ini').write_text('session.upload_progress.enabled=Off\n')
PY
base=(sudo -n docker compose --env-file .env -f scripts/staging/compose.yml -f "$STAGING_COMPOSE_OVERRIDE")
finish() {
 code=$?;trap - EXIT
 set +e
 if [[ -f .env ]]; then bash scripts/staging/host-down.sh > "$private/down.log" 2>&1; down=$?; else down=0; fi
 [[ $down == 0 ]] || code=1
 python3 - "$evidence/cleanup.json" "$down" <<'PY'
from pathlib import Path
import json,sys
root=Path('/home/ryan/jovian-staging')
Path(sys.argv[1]).write_text(json.dumps({'teardownExit':int(sys.argv[2]),'envRemoved':not(root/'src/.env').exists(),'stateRemoved':not(root/'state').exists()},indent=2)+'\n')
PY
 echo "PROOF_EVIDENCE=$(basename "$candidate_root")"
 [[ $code == 0 ]] && echo JOVIAN_NATIVE_PROOF_PASS || echo JOVIAN_NATIVE_PROOF_FAIL
 exit "$code"
}
trap finish EXIT
sudo -n docker build -t "$image" -f "$candidate_root/scripts/jovian-proof/Dockerfile" "$candidate_root" > "$private/build.log" 2>&1
sudo -n docker run --rm --network none --entrypoint php -v "$candidate_root/scripts/jovian-proof:/proof:ro" "$image" -l /proof/fixture.php > "$private/php-lint.log" 2>&1
python3 scripts/staging/generate-env.py > "$private/env-generation.log" 2>&1
printf 'STAGING_REVISION=%s\n' "$games_revision" >> .env
bash scripts/staging/host-up.sh > "$private/up.log" 2>&1
state=/home/ryan/jovian-staging/state
mkdir -p "$state/elytra/repositories"
"${base[@]}" up -d --no-deps --force-recreate elytra > "$private/elytra-bind.log" 2>&1
STAGING_KEEP_SERVER=1 bash scripts/staging/host-smoke.sh minecraft-paper > "$private/purchase.log" 2>&1
mv "$state/evidence/.kept-server.json" "$private/kept-server.json"
uuid=$(python3 -c 'import json,sys;print(json.load(open(sys.argv[1]))["uuid"])' "$private/kept-server.json")
mkdir -m 700 "$state/jovian-proof"
php_step() {
 "${base[@]}" exec -T -e PROOF_PHASE="$1" -e PROOF_SERVER_UUID="$uuid" panel php < "$candidate_root/scripts/jovian-proof/fixture.php" > "$private/$1.log" 2>&1
 grep -qx JOVIAN_PROOF_STEP_COMPLETE "$private/$1.log"
 test -s "$state/jovian-proof/$1.json"
 sudo -n chown -R "$(id -u):$(id -g)" "$state/jovian-proof"
}
php_step setup
browser() {
 sudo -n docker run --rm --network jovian-staging --user "$(id -u):$(id -g)" --env-file .env -e HOME=/tmp \
  -v "$candidate_root/scripts/jovian-proof:/proof:ro" -v "$state/jovian-proof:/private" -v "$evidence:/evidence" \
  jovian-staging-smoke:worktree node /proof/browser.cjs "$1" > "$private/browser-$1.log" 2>&1
}
browser hidden
php_step configuration
cp "$state/jovian-proof/configuration.json" "$evidence/"
python3 - "$uuid" "$evidence" "$image" "$candidate_root" "$source_revision" <<'PY'
from pathlib import Path
import json,subprocess,sys,hashlib
uuid,out,image,root,revision=sys.argv[1:];out=Path(out);root=Path(root)
item=json.loads(subprocess.check_output(['sudo','-n','docker','inspect',uuid],text=True))[0]
startup=next(x.split('=',1)[1] for x in item['Config']['Env'] if x.startswith('STARTUP='))
args=subprocess.check_output(['sudo','-n','docker','top',uuid,'-eo','pid,args'],text=True)
checks={'containerStartupHasRealOverride':'-Djovian.hidden.probe=jovian-runtime-only-fixture' in startup,'containerStartupIsMasked':'-Djovian.hidden.probe=[hidden]' in startup,'liveJavaProcessHasRealOverride':'-Djovian.hidden.probe=jovian-runtime-only-fixture' in args}
assert checks['containerStartupHasRealOverride'] and checks['liveJavaProcessHasRealOverride'] and not checks['containerStartupIsMasked']
(out/'elytra-runtime.json').write_text(json.dumps(checks,indent=2)+'\n')
panel=subprocess.check_output(['sudo','-n','docker','compose','--env-file','.env','-f','scripts/staging/compose.yml','ps','-q','panel'],text=True).strip()
info=subprocess.check_output(['sudo','-n','docker','exec',panel,'php-fpm','-i'],text=True,stderr=subprocess.DEVNULL)
fields={}
for line in info.splitlines():
 if ' => ' in line:
  k,v=line.split(' => ',1)
  if k in ('PHP Version','Server API','session.upload_progress.enabled'):fields[k]=v
assert fields=={'PHP Version':'8.4.28','Server API':'FPM/FastCGI','session.upload_progress.enabled':'Off => Off'}
files=['app/Services/Servers/StartupCommandService.php','app/Services/Servers/ServerConfigurationStructureService.php','app/Services/Elytra/ElytraJobService.php']
hashes={}
for p in files:
 expected=hashlib.sha256((root/p).read_bytes()).hexdigest()
 actual=subprocess.check_output(['sudo','-n','docker','exec',panel,'php','-r','echo hash_file("sha256", "/app/'+p+'");'],text=True).strip()
 assert actual==expected
 hashes[p]=actual
runtime={'sourceRevision':revision,'sourceBaseTag':'v5.0.6-php8.4.28','baseTagCommit':'cd184b428c5703fdc63bc5bfa714873158603882','gamesHarnessRevision':'17716465cb8133b273fe6da43630c98c44a1a4a3','localCandidateImageId':subprocess.check_output(['sudo','-n','docker','image','inspect',image,'--format','{{.Id}}'],text=True).strip(),'phpFpm':fields,'runtimeSourceSha256':hashes,'published':False}
(out/'provenance.json').write_text(json.dumps(runtime,indent=2)+'\n')
PY
php_step file-before
browser backup
php_step file-after
cp "$state/jovian-proof/file-before.json" "$state/jovian-proof/file-after.json" "$evidence/"
browser restore
php_step late-update
cp "$state/jovian-proof/late-update.json" "$evidence/"
browser after-late
python3 - "$evidence" <<'PY'
from pathlib import Path
import json,sys,datetime
p=Path(sys.argv[1]);checks={}
for mode in ('hidden','backup','restore','after-late'):
 checks[mode+'Browser']=json.loads((p/(mode+'-browser.json')).read_text())['pass']
checks['realDaemonValues']=json.loads((p/'elytra-runtime.json').read_text())['liveJavaProcessHasRealOverride']
checks['lateUpdatesIgnored']=json.loads((p/'late-update.json').read_text())['entireJobRowUnchanged']
assert all(checks.values())
(p/'result.json').write_text(json.dumps({'capturedAt':datetime.datetime.now(datetime.timezone.utc).isoformat(),'checks':checks,'pass':all(checks.values())},indent=2)+'\n')
PY
