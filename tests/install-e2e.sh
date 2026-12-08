#!/usr/bin/env bash
set -euo pipefail
trap 'echo "Install E2E failed around line $LINENO" >&2' ERR
SMOKE="$RUNNER_TEMP/drama.tmd.pet"
cp -a "$BUNDLE" "$SMOKE"
# Must start with a pristine site; the ZIP may never ship any private state.
test ! -e "$SMOKE/shared"
test ! -e "$SMOKE/current"
test ! -e "$SMOKE/public/.env"
test ! -e "$SMOKE/public/storage"
php -r '$p=new PDO("mysql:host=127.0.0.1;port=3306","root","aidrama-ci-only");$p->exec("CREATE DATABASE aidrama_install_e2e CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");'
php -d disable_functions=symlink -S 127.0.0.1:18868 -t "$SMOKE/public" > "$RUNNER_TEMP/setup-server.log" 2>&1 &
SERVER_PID=$!
trap 'kill "$SERVER_PID" 2>/dev/null || true' EXIT
sleep 2
COOKIE="$RUNNER_TEMP/setup-cookies"
curl -fsS -c "$COOKIE" http://127.0.0.1:18868/ > "$RUNNER_TEMP/first.html"
grep -q '验证安装身份' "$RUNNER_TEMP/first.html"
test -s "$SMOKE/shared/setup-token.txt"
TOKEN="$(cat "$SMOKE/shared/setup-token.txt")"
CSRF="$(sed -n 's/.*name="csrf" value="\([a-f0-9]*\)".*/\1/p' "$RUNNER_TEMP/first.html" | head -1)"
test -n "$CSRF"
curl -fsS -b "$COOKIE" -c "$COOKIE" \
  --data-urlencode "csrf=$CSRF" --data-urlencode "action=unlock" \
  --data-urlencode "setup_token=$TOKEN" \
  http://127.0.0.1:18868/ > "$RUNNER_TEMP/unlocked.html"
grep -q '网站与数据库配置' "$RUNNER_TEMP/unlocked.html"
CSRF="$(sed -n 's/.*name="csrf" value="\([a-f0-9]*\)".*/\1/p' "$RUNNER_TEMP/unlocked.html" | head -1)"
test -n "$CSRF"
curl -sS --max-time 150 -D "$RUNNER_TEMP/install.headers" \
  -b "$COOKIE" -c "$COOKIE" \
  --data-urlencode "csrf=$CSRF" --data-urlencode "action=install" \
  --data-urlencode 'app_url=http://127.0.0.1:18868' \
  --data-urlencode 'db_host=127.0.0.1' --data-urlencode 'db_port=3306' \
  --data-urlencode 'db_name=aidrama_install_e2e' --data-urlencode 'db_user=root' \
  --data-urlencode 'db_password=aidrama-ci-only' \
  --data-urlencode 'admin_password=7' \
  --data-urlencode 'admin_confirm=7' \
  http://127.0.0.1:18868/ > "$RUNNER_TEMP/result.html"
if ! grep -qi 'Location: /login' "$RUNNER_TEMP/install.headers"; then
  echo "Installer did not redirect to login. Diagnostics:"
  tail -35 "$RUNNER_TEMP/result.html"
  tail -35 "$RUNNER_TEMP/setup-server.log"
  exit 1
fi
test ! -e "$SMOKE/current"
test -f "$SMOKE/shared/active-version"
test "$(cat "$SMOKE/shared/active-version")" = "$(ls "$SMOKE/releases" | sort -V | tail -n1)"
test -f "$SMOKE/shared/install.lock"
test -s "$SMOKE/shared/.env"
grep -q '^APP_KEY=base64:' "$SMOKE/shared/.env"
test -f "$SMOKE/shared/storage/app/private/admin.hash"
grep -q '^sha256' "$SMOKE/shared/storage/app/private/admin.hash"
test ! -e "$SMOKE/shared/setup-token.txt"
test ! -e "$SMOKE/public/.env"
test ! -e "$SMOKE/public/storage"
test ! -e "$SMOKE/releases/$(cat "$SMOKE/shared/active-version")/.env"
test ! -e "$SMOKE/releases/$(cat "$SMOKE/shared/active-version")/storage"
curl -fsS -b "$COOKIE" -c "$COOKIE" http://127.0.0.1:18868/login > "$RUNNER_TEMP/login.html"
grep -q 'data-theme-select aria-label="界面主题"' "$RUNNER_TEMP/login.html"
if grep -Fq "@include('theme-control')" "$RUNNER_TEMP/login.html"; then echo 'Uncompiled theme include: login' >&2; exit 1; fi
grep -q 'AIDrama' "$RUNNER_TEMP/login.html"
if grep -Eq 'name="username"[^>]*(placeholder|value)="admin"' "$RUNNER_TEMP/login.html"; then
  echo 'Login account must not suggest or prefill admin' >&2
  exit 1
fi
grep -q 'name="username" value=""' "$RUNNER_TEMP/login.html"
TOKEN_LOGIN="$(sed -n 's/.*name="_token" value="\([^"]*\)".*/\1/p' "$RUNNER_TEMP/login.html" | head -1)"
test -n "$TOKEN_LOGIN"
curl -sS -b "$COOKIE" -c "$COOKIE" -D "$RUNNER_TEMP/login.headers" \
  --data-urlencode "_token=$TOKEN_LOGIN" --data-urlencode 'password=7' \
  http://127.0.0.1:18868/login > "$RUNNER_TEMP/login-response.html"
if ! grep -qi 'location: http://127.0.0.1:18868' "$RUNNER_TEMP/login.headers" &&
   ! grep -qi 'location: /' "$RUNNER_TEMP/login.headers"; then
  echo 'Short admin password did not authenticate'
  tail -40 "$RUNNER_TEMP/setup-server.log"
  cat "$RUNNER_TEMP/login.headers"
  exit 1
fi
# Regression: Laravel 13 cached config MUST keep all core service providers.
# Previous AIDrama config/app.php omitted app.providers, causing HTTP 500
# with "Target class [view] does not exist" when config:cache was present.
ACTIVE="$(cat "$SMOKE/shared/active-version")"
APP_DIR="$SMOKE/releases/$ACTIVE"
PRIVATE_BOOTSTRAP="$SMOKE/shared/storage/framework/cache/bootstrap/$ACTIVE"
# ZIPs exclude bootstrap/cache entirely: release code is non-writable on
# production hosts, but a page must still boot using private shared cache.
test ! -d "$APP_DIR/bootstrap/cache"
test -d "$PRIVATE_BOOTSTRAP"
chmod -R a-w "$APP_DIR/bootstrap"
curl -fsS -b "$COOKIE" http://127.0.0.1:18868/login > "$RUNNER_TEMP/login-readonly-release.html"
grep -q 'AIDrama' "$RUNNER_TEMP/login-readonly-release.html"
test -s "$PRIVATE_BOOTSTRAP/packages.php"
test -s "$PRIVATE_BOOTSTRAP/services.php"
echo "Read-only release with no bootstrap/cache booted successfully"
# Restore CI fixture permissions so later delete/recovery test can unlink it.
chmod -R u+w "$APP_DIR/bootstrap"
(cd "$APP_DIR" && php artisan config:cache)
php -r '$cfg=require $argv[1];$ps=$cfg["app"]["providers"]??[];if(!in_array(\Illuminate\View\ViewServiceProvider::class,$ps,true)||!in_array(\Illuminate\Session\SessionServiceProvider::class,$ps,true)){fwrite(STDERR,"Missing Laravel default providers in config cache\n");exit(1);}' "$PRIVATE_BOOTSTRAP/config.php"
curl -fsS -b "$COOKIE" http://127.0.0.1:18868/login > "$RUNNER_TEMP/login-with-cached-config.html"
grep -q 'AIDrama' "$RUNNER_TEMP/login-with-cached-config.html"
(cd "$APP_DIR" && php artisan config:clear)
# Confirm both model categories and the authenticated update center are reachable.
curl -fsS -b "$COOKIE" http://127.0.0.1:18868/settings > "$RUNNER_TEMP/models.html"
grep -q '文本模型' "$RUNNER_TEMP/models.html"
grep -q '图片模型' "$RUNNER_TEMP/models.html"
grep -q '检测可用模型' "$RUNNER_TEMP/models.html"
grep -q 'model-detected-list' "$RUNNER_TEMP/models.html"
DETECT_ANON_CODE="$(curl -sS -o /dev/null -w '%{http_code}' -X POST \
  'http://127.0.0.1:18868/settings/models/detect')"
# CSRF middleware may reject a completely unauthenticated POST with 419
# before the administrator session gate returns 302.
test "$DETECT_ANON_CODE" = "419" || test "$DETECT_ANON_CODE" = "302"
DETECT_INVALID_CODE="$(curl -sS -b "$COOKIE" -H "X-CSRF-TOKEN: $(sed -n 's/.*name="csrf-token" content="\([^"]*\)".*/\1/p' "$RUNNER_TEMP/models.html" | head -1)" \
  -H 'Accept: application/json' -H 'Content-Type: application/json' -X POST \
  --data '{"kind":"text","api_base":"http://127.0.0.1/v1","api_key":"fake"}' \
  -o "$RUNNER_TEMP/detect-invalid.json" -w '%{http_code}' \
  'http://127.0.0.1:18868/settings/models/detect')"
test "$DETECT_INVALID_CODE" = "422"
curl -fsS -b "$COOKIE" http://127.0.0.1:18868/updates > "$RUNNER_TEMP/updates.html"
grep -q '检查更新' "$RUNNER_TEMP/updates.html"
grep -q '一键更新' "$RUNNER_TEMP/updates.html"
grep -q '视觉风格库' "$RUNNER_TEMP/updates.html"
grep -q 'data-library="styles"' "$RUNNER_TEMP/updates.html"
if grep -q 'data-library="skills"' "$RUNNER_TEMP/updates.html"; then echo "Retired skill library update control still visible" >&2; exit 1; fi
# Version checks and apply endpoints must remain scoped to authorized admins.
INVALID_LIBRARY_CODE="$(curl -sS -b "$COOKIE" -o /dev/null -w '%{http_code}' \
  'http://127.0.0.1:18868/updates/libraries/check?kind=not_allowed')"
test "$INVALID_LIBRARY_CODE" = "422"
grep -q '提示词管理' "$RUNNER_TEMP/models.html"
grep -q 'Seedance' "$RUNNER_TEMP/models.html"
grep -q '可灵 Kling' "$RUNNER_TEMP/models.html"
# Exercise actual project Blade rendering and form validation, not just route listing.
curl -fsS -b "$COOKIE" http://127.0.0.1:18868/ > "$RUNNER_TEMP/dashboard.html"
grep -q 'data-theme-select aria-label="界面主题"' "$RUNNER_TEMP/dashboard.html"
if grep -Fq "@include('theme-control')" "$RUNNER_TEMP/dashboard.html"; then echo 'Uncompiled theme include: dashboard' >&2; exit 1; fi
PROJECT_CSRF="$(sed -n 's/.*name="csrf-token" content="\([^"]*\)".*/\1/p' "$RUNNER_TEMP/dashboard.html" | head -1)"
test -n "$PROJECT_CSRF"
curl -sS -b "$COOKIE" -c "$COOKIE" -D "$RUNNER_TEMP/project-create.headers" \
  --data-urlencode "_token=$PROJECT_CSRF" \
  --data-urlencode 'name=AI 口播创作测试' \
  --data-urlencode 'script=主持人站在摄像头前介绍产品。' \
  --data-urlencode 'style=这段旧风格输入必须忽略' \
  --data-urlencode 'shot_limit=15' \
  --data-urlencode 'script_mode=mixed' \
  --data-urlencode 'frame_ratio=portrait' \
  --data-urlencode 'style_preset=guofeng_3d' \
  --data-urlencode 'skills_present=1' \
  --data-urlencode 'skill_keys[]=continuity' \
  http://127.0.0.1:18868/projects > "$RUNNER_TEMP/project-create.html"
PROJECT_URL="$(sed -n 's/^[Ll]ocation: \(.*\/projects\/[0-9]*\).*/\1/p' "$RUNNER_TEMP/project-create.headers" | head -1 | tr -d '\r')"
test -n "$PROJECT_URL"
curl -fsS -b "$COOKIE" "$PROJECT_URL" > "$RUNNER_TEMP/project-details.html"
grep -q '创作形式' "$RUNNER_TEMP/project-details.html"
grep -q '文案＋口播' "$RUNNER_TEMP/project-details.html"
grep -q '资产清单' "$RUNNER_TEMP/project-details.html"
grep -q '项目画面比例' "$RUNNER_TEMP/project-details.html"
grep -q '风格库' "$RUNNER_TEMP/project-details.html"
if grep -q '技能库' "$RUNNER_TEMP/project-details.html"; then echo "Retired skill library project control still visible" >&2; exit 1; fi
php -r '$p=new PDO("mysql:host=127.0.0.1;dbname=aidrama_install_e2e;charset=utf8mb4","root","aidrama-ci-only");$s=$p->prepare("SELECT frame_ratio,style_preset,creative_skills,style FROM projects WHERE id=?");$s->execute([(int)$argv[1]]);$r=$s->fetch(PDO::FETCH_ASSOC);if(!$r||$r["frame_ratio"]!=="portrait"||$r["style_preset"]!=="guofeng_3d"||$r["style"]!=="3D 国风动画"||in_array("continuity",json_decode($r["creative_skills"]??"[]",true)??[],true)){fwrite(STDERR,"Project style assertion failed: ".json_encode($r,JSON_UNESCAPED_UNICODE)."\\n");exit(1);}' "${PROJECT_URL##*/}"
echo "Project portrait ratio and style preset persisted; retired skill inputs ignored"
# Verify private client-product image upload, session gate, and preview.
PROJECT_ID="${PROJECT_URL##*/}"
# The storyboard POST must always navigate back to its own progress area,
# not restore the prior scroll position of the (formerly huge) image list.
curl -sS -b "$COOKIE" -c "$COOKIE" -D "$RUNNER_TEMP/storyboard-submit.headers" \
  -H "X-CSRF-TOKEN: $PROJECT_CSRF" -X POST \
  "http://127.0.0.1:18868/projects/$PROJECT_ID/generate" \
  -o "$RUNNER_TEMP/storyboard-submit.html"
grep -qi 'location: .*#generation-state' "$RUNNER_TEMP/storyboard-submit.headers"
# Stop the CI-only queued job: remaining tests exercise image access, not AI calls.
php -r '$p=new PDO("mysql:host=127.0.0.1;dbname=aidrama_install_e2e","root","aidrama-ci-only");$p->prepare("DELETE FROM generation_jobs WHERE project_id=?")->execute([(int)$argv[1]]);$p->prepare("UPDATE projects SET status=\x27draft\x27 WHERE id=?")->execute([(int)$argv[1]]);' "$PROJECT_ID"
curl -fsS -b "$COOKIE" "$PROJECT_URL" > "$RUNNER_TEMP/project-after-queue.html"
grep -q 'project-style-selector' "$RUNNER_TEMP/project-after-queue.html"
grep -q 'project-custom-style' "$RUNNER_TEMP/project-after-queue.html"
echo "Preset style hides manual input and storyboard POST returns to generation progress anchor"
ASSET_ID="$(php -r '$p=new PDO("mysql:host=127.0.0.1;dbname=aidrama_install_e2e","root","aidrama-ci-only");$s=$p->prepare("INSERT INTO assets (project_id,type,name,description,source_kind,image_status,created_at,updated_at) VALUES (?,?,?,?,?,?,NOW(),NOW())");$s->execute([(int)$argv[1],"prop","客户Logo","原始商标图","upload","pending"]);echo $p->lastInsertId();' "$PROJECT_ID")"
test -n "$ASSET_ID"
php -r '$im=imagecreatetruecolor(3,3);imagepng($im,$argv[1]);imagedestroy($im);' "$RUNNER_TEMP/client-logo.png"
curl -sS -b "$COOKIE" -c "$COOKIE" -D "$RUNNER_TEMP/logo-upload.headers" \
  -F "_token=$PROJECT_CSRF" -F "image=@$RUNNER_TEMP/client-logo.png;type=image/png" \
  "http://127.0.0.1:18868/projects/$PROJECT_ID/assets/$ASSET_ID/upload" \
  -o "$RUNNER_TEMP/logo-upload.html"
grep -qi '^Location:' "$RUNNER_TEMP/logo-upload.headers"
curl -fsS -b "$COOKIE" "http://127.0.0.1:18868/projects/$PROJECT_ID/assets/$ASSET_ID/file" -o "$RUNNER_TEMP/private-logo.png"
test -s "$RUNNER_TEMP/private-logo.png"
# Compact cached private thumbnails must not expose assets anonymously.
curl -fsS -b "$COOKIE" "http://127.0.0.1:18868/projects/$PROJECT_ID/assets/$ASSET_ID/thumbnail" -o "$RUNNER_TEMP/client-logo-thumb"
php -r '$i=getimagesize($argv[1]);if(!$i || $i[0]>320 || $i[1]>320)exit(1);' "$RUNNER_TEMP/client-logo-thumb"
THUMB_ANON_CODE="$(curl -sS -o /dev/null -w '%{http_code}' "http://127.0.0.1:18868/projects/$PROJECT_ID/assets/$ASSET_ID/thumbnail")"
test "$THUMB_ANON_CODE" = "302"
# Actual download endpoint sets server-enforced attachment and a UTF-8 asset
# title (not a random 32-character storage name).
curl -fsS -b "$COOKIE" -D "$RUNNER_TEMP/logo-download.headers" \
  "http://127.0.0.1:18868/projects/$PROJECT_ID/assets/$ASSET_ID/download" \
  -o "$RUNNER_TEMP/client-logo-download"
cmp "$RUNNER_TEMP/private-logo.png" "$RUNNER_TEMP/client-logo-download"
grep -qi '^content-disposition: attachment' "$RUNNER_TEMP/logo-download.headers"
grep -qi 'filename\*=utf-8' "$RUNNER_TEMP/logo-download.headers"
DOWNLOAD_ANON_CODE="$(curl -sS -o /dev/null -w '%{http_code}' "http://127.0.0.1:18868/projects/$PROJECT_ID/assets/$ASSET_ID/download")"
test "$DOWNLOAD_ANON_CODE" = "302"
FILE_ANON_CODE="$(curl -sS -o /dev/null -w '%{http_code}' "http://127.0.0.1:18868/projects/$PROJECT_ID/assets/$ASSET_ID/file")"
test "$FILE_ANON_CODE" = "302"
curl -fsS -b "$COOKIE" "$PROJECT_URL" > "$RUNNER_TEMP/project-with-logo.html"
grep -q '已上传真实参考图' "$RUNNER_TEMP/project-with-logo.html"
grep -q 'asset-download-button' "$RUNNER_TEMP/project-with-logo.html"
grep -q 'asset-lightbox' "$RUNNER_TEMP/project-with-logo.html"
grep -q '/thumbnail' "$RUNNER_TEMP/project-with-logo.html"
echo "Private thumbnail, modal preview and UTF-8 asset-name download passed"
# Exercise authenticated AI-image endpoint and ensure its error is machine-readable.
SCENE_ID="$(php -r '$p=new PDO("mysql:host=127.0.0.1;dbname=aidrama_install_e2e","root","aidrama-ci-only");$s=$p->prepare("INSERT INTO assets (project_id,type,name,description,source_kind,image_status,created_at,updated_at) VALUES (?,?,?,?,?,?,NOW(),NOW())");$s->execute([(int)$argv[1],"scene","普通庭院","空旷的庭院","generate","pending"]);echo $p->lastInsertId();' "$PROJECT_ID")"
curl -fsS -b "$COOKIE" "$PROJECT_URL" > "$RUNNER_TEMP/project-with-scene.html"
grep -q "data-generate-url=\"/projects/$PROJECT_ID/assets/$SCENE_ID/generate\"" "$RUNNER_TEMP/project-with-scene.html"
SCENE_HTTP="$(curl -sS -b "$COOKIE" -H "X-CSRF-TOKEN: $PROJECT_CSRF" -H 'Accept: application/json' \
  -X POST "http://127.0.0.1:18868/projects/$PROJECT_ID/assets/$SCENE_ID/generate" \
  -o "$RUNNER_TEMP/scene-generation-error.json" -w '%{http_code}')"
test "$SCENE_HTTP" = "422"
php -r '$j=json_decode(file_get_contents($argv[1]),true);if(($j["status"]??"")!=="error"||!str_contains($j["error"]??"","图片")||!str_contains($j["error"]??"","编号"))exit(1);' "$RUNNER_TEMP/scene-generation-error.json"
echo "Image-generation request diagnostics and route-generated URLs passed"

# Multi-account smoke through the installed HTTP application (real cookies,
# session rotation and CSRF). No model provider requests are made.
BASE_URL="http://127.0.0.1:18868"
USER_COOKIE="$RUNNER_TEMP/account-user.cookies"
INVITE_COOKIE="$RUNNER_TEMP/account-invited.cookies"
ADMIN_CSRF="$PROJECT_CSRF"
curl -fsS -b "$COOKIE" "$BASE_URL/admin" > "$RUNNER_TEMP/accounts.html"
grep -q 'aria-label="管理导航"' "$RUNNER_TEMP/accounts.html"
grep -q 'aria-label="搜索账号"' "$RUNNER_TEMP/accounts.html"
grep -q '公开注册：关闭' "$RUNNER_TEMP/accounts.html"
curl -fsS -b "$COOKIE" "$BASE_URL/admin/groups" > "$RUNNER_TEMP/admin-groups.html"
grep -q '新建分组' "$RUNNER_TEMP/admin-groups.html"
curl -fsS -b "$COOKIE" "$BASE_URL/admin/system" > "$RUNNER_TEMP/admin-system.html"
grep -q 'id="check-update"' "$RUNNER_TEMP/admin-system.html"
grep -q 'data-library="styles"' "$RUNNER_TEMP/admin-system.html"
grep -q '错误日志' "$RUNNER_TEMP/admin-system.html"
curl -fsS -b "$COOKIE" "$BASE_URL/admin/logs" > "$RUNNER_TEMP/admin-logs.html"
grep -q '搜索错误日志' "$RUNNER_TEMP/admin-logs.html"
grep -q '清空日志' "$RUNNER_TEMP/admin-logs.html"
curl -fsS -b "$COOKIE" "$BASE_URL/accounts" >/dev/null
test "$(curl -sS -o /dev/null -w '%{http_code}' "$BASE_URL/register")" = "403"
curl -fsS -b "$COOKIE" --data-urlencode "_token=$ADMIN_CSRF" --data-urlencode 'open=1' "$BASE_URL/accounts/registration" > /dev/null
curl -fsS -c "$USER_COOKIE" "$BASE_URL/register" > "$RUNNER_TEMP/register.html"
grep -q 'data-theme-select aria-label="界面主题"' "$RUNNER_TEMP/register.html"
if grep -Fq "@include('theme-control')" "$RUNNER_TEMP/register.html"; then echo 'Uncompiled theme include: register' >&2; exit 1; fi
REG_CSRF="$(sed -n 's/.*name="_token" value="\([^"]*\)".*/\1/p' "$RUNNER_TEMP/register.html" | head -1)"
test -n "$REG_CSRF"
curl -fsS -b "$USER_COOKIE" -c "$USER_COOKIE" --data-urlencode "_token=$REG_CSRF" --data-urlencode 'username=ci-public-user' --data-urlencode 'password=TestPublic123!' --data-urlencode 'password_confirmation=TestPublic123!' "$BASE_URL/register" > /dev/null
curl -fsS -b "$USER_COOKIE" "$BASE_URL/" > "$RUNNER_TEMP/user-dashboard.html"
grep -q 'data-theme-select aria-label="界面主题"' "$RUNNER_TEMP/user-dashboard.html"
if grep -Fq "@include('theme-control')" "$RUNNER_TEMP/user-dashboard.html"; then echo 'Uncompiled theme include: user-dashboard' >&2; exit 1; fi
grep -q 'ci-public-user' "$RUNNER_TEMP/user-dashboard.html"
if grep -q 'AI 口播创作测试' "$RUNNER_TEMP/user-dashboard.html"; then echo 'Cross-account project leak' >&2; exit 1; fi
test "$(curl -sS -b "$USER_COOKIE" -o /dev/null -w '%{http_code}' "$PROJECT_URL")" = "404"
test "$(curl -sS -b "$USER_COOKIE" -o /dev/null -w '%{http_code}' "$BASE_URL/projects/$PROJECT_ID/assets/$ASSET_ID/download")" = "404"
test "$(curl -sS -b "$USER_COOKIE" -o /dev/null -w '%{http_code}' "$BASE_URL/updates")" = "403"
test "$(curl -sS -b "$USER_COOKIE" -o /dev/null -w '%{http_code}' "$BASE_URL/accounts")" = "403"
for SECTION in admin admin/groups admin/system admin/logs; do
  test "$(curl -sS -b "$USER_COOKIE" -o /dev/null -w '%{http_code}' "$BASE_URL/$SECTION")" = "403"
done
if grep -q 'href="[^"]*/admin"' "$RUNNER_TEMP/user-dashboard.html"; then echo 'Ordinary user sees management navigation' >&2; exit 1; fi
curl -fsS -b "$COOKIE" "$BASE_URL/admin?q=ci-public-user" > "$RUNNER_TEMP/admin-filter.html"
grep -q 'ci-public-user' "$RUNNER_TEMP/admin-filter.html"
curl -fsS -b "$COOKIE" "$BASE_URL/admin?q=no-matching-user-ci" > "$RUNNER_TEMP/admin-empty.html"
grep -q '没有匹配的用户' "$RUNNER_TEMP/admin-empty.html"
USER_CSRF="$(sed -n 's/.*name="csrf-token" content="\([^"]*\)".*/\1/p' "$RUNNER_TEMP/user-dashboard.html" | head -1)"
curl -fsS -b "$USER_COOKIE" -D "$RUNNER_TEMP/user-project.headers" --data-urlencode "_token=$USER_CSRF" --data-urlencode 'name=用户独立项目' --data-urlencode 'script=独立测试剧本' --data-urlencode 'style=测试风格' --data-urlencode 'shot_limit=15' "$BASE_URL/projects" >/dev/null
USER_PROJECT="$(sed -n 's/^[Ll]ocation: \(.*\/projects\/[0-9]*\).*/\1/p' "$RUNNER_TEMP/user-project.headers" | head -1 | tr -d '\r')"
test -n "$USER_PROJECT"
curl -fsS -b "$USER_COOKIE" "$USER_PROJECT" >/dev/null
test "$(curl -sS -b "$COOKIE" -o /dev/null -w '%{http_code}' "$USER_PROJECT")" = "404"
curl -fsS -b "$COOKIE" --data-urlencode "_token=$ADMIN_CSRF" --data-urlencode 'open=0' "$BASE_URL/accounts/registration" >/dev/null
curl -fsS -b "$COOKIE" --data-urlencode "_token=$ADMIN_CSRF" --data-urlencode 'name=CI Invite Group' "$BASE_URL/accounts/groups" >/dev/null
GROUP_ID="$(php -r '$p=new PDO("mysql:host=127.0.0.1;dbname=aidrama_install_e2e","root","aidrama-ci-only");echo $p->query("SELECT id FROM account_groups WHERE name=\"CI Invite Group\"")->fetchColumn();')"
test -n "$GROUP_ID"
curl -fsS -b "$COOKIE" --data-urlencode "_token=$ADMIN_CSRF" --data-urlencode 'kind=text' --data-urlencode 'api_base=https://api.openai.com/v1' --data-urlencode 'api_key=ci-invite-group-secret' --data-urlencode 'model=ci-group-text' "$BASE_URL/accounts/groups/$GROUP_ID/model" >/dev/null
curl -fsS -b "$COOKIE" -c "$COOKIE" --data-urlencode "_token=$ADMIN_CSRF" "$BASE_URL/accounts/groups/$GROUP_ID/invite" >/dev/null
curl -fsS -b "$COOKIE" "$BASE_URL/admin/groups" > "$RUNNER_TEMP/group-invite.html"
INVITE_URL="$(sed -n 's/.*id="new-invite" readonly value="\([^"]*\)".*/\1/p' "$RUNNER_TEMP/group-invite.html" | head -1)"
test -n "$INVITE_URL"
INVITE_TOKEN="${INVITE_URL##*invite=}"
curl -fsS -c "$INVITE_COOKIE" "$INVITE_URL" > "$RUNNER_TEMP/invite-register.html"
grep -q 'data-theme-select aria-label="界面主题"' "$RUNNER_TEMP/invite-register.html"
if grep -Fq "@include('theme-control')" "$RUNNER_TEMP/invite-register.html"; then echo 'Uncompiled theme include: invite-register' >&2; exit 1; fi
INVITE_CSRF="$(sed -n 's/.*name="_token" value="\([^"]*\)".*/\1/p' "$RUNNER_TEMP/invite-register.html" | head -1)"
test -n "$INVITE_CSRF"
curl -fsS -b "$INVITE_COOKIE" -c "$INVITE_COOKIE" --data-urlencode "_token=$INVITE_CSRF" --data-urlencode "invite=$INVITE_TOKEN" --data-urlencode 'username=ci-invited-user' --data-urlencode 'password=TestInvited123!' --data-urlencode 'password_confirmation=TestInvited123!' "$BASE_URL/register" >/dev/null
curl -fsS -b "$INVITE_COOKIE" "$BASE_URL/settings" > "$RUNNER_TEMP/invited-settings.html"
grep -q 'data-theme-select aria-label="界面主题"' "$RUNNER_TEMP/invited-settings.html"
if grep -Fq "@include('theme-control')" "$RUNNER_TEMP/invited-settings.html"; then echo 'Uncompiled theme include: invited-settings' >&2; exit 1; fi
grep -q 'ci-group-text' "$RUNNER_TEMP/invited-settings.html"
if grep -q 'ci-invite-group-secret' "$RUNNER_TEMP/invited-settings.html"; then echo 'Group key leaked' >&2; exit 1; fi
test "$(curl -sS -o /dev/null -w '%{http_code}' "$INVITE_URL")" = "404"
test "$(curl -sS -b "$INVITE_COOKIE" -o /dev/null -w '%{http_code}' "$USER_PROJECT")" = "404"
echo "Installed HTTP multi-account registration, invitations, model source and project isolation passed"




curl -fsS -b "$COOKIE" http://127.0.0.1:18868/updates/status > "$RUNNER_TEMP/update-state.json"
grep -q 'idle' "$RUNNER_TEMP/update-state.json"
# Old terminal status must not be mistaken for a newly locked update.
UPDATE_STATE="$SMOKE/shared/update-state.json"
UPDATE_LOCK="$SMOKE/shared/update-process.lock"
printf '{"status":"done","message":"old attempt","attempt_id":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"}\n' > "$UPDATE_STATE"
php -r '$f=fopen($argv[1],"c");if(!flock($f,LOCK_EX))exit(1);file_put_contents($argv[2],"ready");sleep(12);' "$UPDATE_LOCK" "$RUNNER_TEMP/update-lock-ready" &
LOCK_PID=$!
for n in {1..40}; do test -f "$RUNNER_TEMP/update-lock-ready" && break; sleep 0.1; done
test -f "$RUNNER_TEMP/update-lock-ready"
curl -fsS -b "$COOKIE" http://127.0.0.1:18868/updates/status > "$RUNNER_TEMP/update-state-running.json"
php -r '$j=json_decode(file_get_contents($argv[1]),true);if(($j["running"]??false)!==true||$j["status"]!=="checking"||$j["attempt_id"]!=="")exit(1);' "$RUNNER_TEMP/update-state-running.json"
printf '{"status":"downloading","message":"new attempt","attempt_id":"bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb"}\n' > "$UPDATE_STATE"
curl -fsS -b "$COOKIE" http://127.0.0.1:18868/updates/status > "$RUNNER_TEMP/update-state-running.json"
php -r '$j=json_decode(file_get_contents($argv[1]),true);if(($j["running"]??false)!==true||$j["status"]!=="downloading"||$j["attempt_id"]!==str_repeat("b",32))exit(1);' "$RUNNER_TEMP/update-state-running.json"
kill "$LOCK_PID" 2>/dev/null || true
wait "$LOCK_PID" 2>/dev/null || true
curl -fsS -b "$COOKIE" http://127.0.0.1:18868/updates/status > "$RUNNER_TEMP/update-state-interrupted.json"
php -r '$j=json_decode(file_get_contents($argv[1]),true);if(($j["running"]??true)!==false||$j["status"]!=="failed"||$j["attempt_id"]!==str_repeat("b",32))exit(1);' "$RUNNER_TEMP/update-state-interrupted.json"
rm -f "$UPDATE_STATE"
echo "Update lock and stale status recovery passed"
php -r '$p=new PDO("mysql:host=127.0.0.1;dbname=aidrama_install_e2e","root","aidrama-ci-only");$c=$p->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=\"generation_jobs\"")->fetchColumn();if((int)$c!==1)exit(1);'
# Simulate a release generated by an old AIDrama version whose config cache
# lacks app.providers. The new bootstrap must self-heal this generated cache.
LEGACY_CACHE_VERSION="v97.97.97"
cp -a "$APP_DIR" "$SMOKE/releases/$LEGACY_CACHE_VERSION"
printf '%s\n' "$LEGACY_CACHE_VERSION" > "$SMOKE/releases/$LEGACY_CACHE_VERSION/VERSION"
LEGACY_DIR="$SMOKE/releases/$LEGACY_CACHE_VERSION"
(cd "$LEGACY_DIR" && php artisan config:cache)
php -r '$f=$argv[1];$config=require $f;unset($config["app"]["providers"]);file_put_contents($f,"<?php return ".var_export($config,true).";\n");' "$SMOKE/shared/storage/framework/cache/bootstrap/$LEGACY_CACHE_VERSION/config.php"
printf '%s\n' "$LEGACY_CACHE_VERSION" > "$SMOKE/shared/active-version"
curl -fsS -b "$COOKIE" http://127.0.0.1:18868/login > "$RUNNER_TEMP/legacy-cache-recovery.html"
grep -q 'AIDrama' "$RUNNER_TEMP/legacy-cache-recovery.html"
test ! -f "$SMOKE/shared/storage/framework/cache/bootstrap/$LEGACY_CACHE_VERSION/config.php"
printf '%s\n' "$ACTIVE" > "$SMOKE/shared/active-version"
# The newest unapproved release must not bypass the active version marker.
OLD_VERSION="$(cat "$SMOKE/shared/active-version")"
RECOVERY_VERSION="v99.99.99"
INCOMPLETE_VERSION="v100.0.0"
cp -a "$SMOKE/releases/$OLD_VERSION" "$SMOKE/releases/$RECOVERY_VERSION"
printf '%s\n' "$RECOVERY_VERSION" > "$SMOKE/releases/$RECOVERY_VERSION/VERSION"
mkdir -p "$SMOKE/releases/$INCOMPLETE_VERSION"
printf '%s\n' "$INCOMPLETE_VERSION" > "$SMOKE/releases/$INCOMPLETE_VERSION/VERSION"
curl -fsS -b "$COOKIE" http://127.0.0.1:18868/updates > "$RUNNER_TEMP/updates-before-recovery.html"
grep -F ">${OLD_VERSION}</strong>" "$RUNNER_TEMP/updates-before-recovery.html"
# Simulate accidental deletion of the active release.
rm -rf -- "$SMOKE/releases/$OLD_VERSION"
curl -fsS -b "$COOKIE" http://127.0.0.1:18868/login > "$RUNNER_TEMP/login-after-recovery.html"
grep -q 'AIDrama' "$RUNNER_TEMP/login-after-recovery.html"
test "$(cat "$SMOKE/shared/active-version")" = "$RECOVERY_VERSION"
curl -fsS -b "$COOKIE" http://127.0.0.1:18868/updates > "$RUNNER_TEMP/updates-after-recovery.html"
grep -F ">${RECOVERY_VERSION}</strong>" "$RUNNER_TEMP/updates-after-recovery.html"
# Force a PHP startup Error and verify a visible safe diagnostic response.
# Never leave broken code in the test release after the assertion.
# Use a new release path that PHP has never executed, avoiding a cached
# opcache copy of the previously visited v99 entry point.
FAULT_VERSION="v98.98.98"
cp -a "$SMOKE/releases/$RECOVERY_VERSION" "$SMOKE/releases/$FAULT_VERSION"
printf '%s\n' "$FAULT_VERSION" > "$SMOKE/releases/$FAULT_VERSION/VERSION"
ENTRY="$SMOKE/releases/$FAULT_VERSION/public/index.php"
printf '<?php throw new RuntimeException("CI startup failure");\n' > "$ENTRY"
printf '%s\n' "$FAULT_VERSION" > "$SMOKE/shared/active-version"
HTTP_CODE="$(curl -sS -o "$RUNNER_TEMP/startup-error.html" -w '%{http_code}' http://127.0.0.1:18868/login)"
echo "Simulated PHP startup response HTTP $HTTP_CODE"
if ! test "$HTTP_CODE" = "500" ||
   ! grep -q 'AIDrama 启动失败' "$RUNNER_TEMP/startup-error.html" ||
   ! test -s "$SMOKE/shared/storage/logs/bootstrap-error.log"; then
  echo 'Startup error response test failed; diagnostics follow:'
  head -c 900 "$RUNNER_TEMP/startup-error.html" || true
  tail -25 "$RUNNER_TEMP/setup-server.log" || true
  exit 1
fi
printf '%s\n' "$RECOVERY_VERSION" > "$SMOKE/shared/active-version"
echo "E2E install, stale-release recovery and safe PHP startup error diagnostics passed"
