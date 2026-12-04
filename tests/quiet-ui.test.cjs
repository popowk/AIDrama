'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const view=name=>fs.readFileSync('resources/views/'+name+'.blade.php','utf8');
const pages=['layout','login','dashboard','project','settings','updates'];
for(const page of pages){
  assert(!view(page).includes('class="eyebrow"'),page+' must not have decorative slogans');
}
assert(view('layout').includes('<main class="shell"'));
assert(view('layout').includes('aria-current="page"'));
assert(view('layout').includes('role="alert"'));
assert(!view('dashboard').includes('route(\'settings\')'),'no duplicate settings shortcut');
const settings=view('settings');
for(const kind of ['text','image']){
  const start=settings.indexOf('data-model-kind="'+kind+'"');
  const form=settings.slice(start,settings.indexOf('</form>',start));
  assert(form.indexOf('name="api_base"')<form.indexOf('name="api_key"'));
  assert(form.indexOf('name="api_key"')<form.indexOf('class="button outline model-detect"'));
}
assert(settings.includes("field.placeholder='已加密保存，留空保留'"));
assert(settings.includes('data-prompt-version="reference"')&&settings.includes('data-prompt-version="custom"'));
const project=view('project');
for(const marker of ['data-prompt-url','data-recognize-url','fetch(selection.dataset.promptUrl','fetch(form.dataset.recognizeUrl',
  'asset-open-original','asset-download-button','asset-reference-generate','project.images.cleanup',
  'project.backup','project.export','shot.materials','role="status"','可能产生 API 费用','此操作不可撤销'])
  assert(project.includes(marker),'Missing functional or safety affordance '+marker);
assert(!project.includes('点击放大预览'));
assert(project.includes('aria-label="镜头 {{ $shot->sequence }} 提示词平台"'));
const updates=view('updates');
assert(updates.includes('请先备份 MySQL；迁移失败时可能已执行部分结构变更'));
assert(updates.includes("refreshStatus()"));
assert(updates.includes('data-library="{{ $kind }}"'));

const layout=view('layout'),users=view('accounts'),groups=view('admin-groups'),navigation=view('admin-nav');
assert(layout.includes("route('admin.index')"));
assert(!layout.includes("route('accounts.index')")&&!layout.includes("route('updates.index')"),'main navigation has only one management entry');
for(const [name,section] of [['accounts','users'],['admin-groups','groups'],['updates','system']])
    assert(view(name).includes("@include('admin-nav',['section'=>'"+section+"'])"),'shared management navigation: '+name);
for(const route of ['admin.index','admin.groups','admin.system'])assert(navigation.includes(route));
for(const marker of ['name="q"','name="group"','name="status"','accounts.registration','accounts.save','accounts.password.reset','temporary-password'])
    assert(users.includes(marker),'missing user operation '+marker);
for(const marker of ['accounts.groups.create','accounts.groups.limits','accounts.groups.model','accounts.groups.invite','accounts.invites.revoke','new-invite','查看成员','name="api_key"'])
    assert(groups.includes(marker),'missing group operation '+marker);
assert.equal((groups.match(/route\('accounts.groups.limits'/g)||[]).length,1,'one name and quota form per group');
assert(!groups.includes("route('accounts.groups.rename')"),'no duplicate rename form');
assert.equal((updates.match(/id="check-update"/g)||[]).length,1,'one update check control');
assert(!updates.includes('library-check'),'redundant check button removed');
assert(updates.includes("checkBtn.addEventListener('click',()=>checkLibraryVersions())"));
assert(updates.includes("button.dataset.available!=='1'"),'update buttons are disabled until known available');
const vm=require('node:vm');
for(const name of ['updates','admin-copy','admin-groups']){
    for(const match of view(name).matchAll(/<script>([\s\S]*?)<\/script>/g))
        new vm.Script(match[1].replace(/@json\(route\('[^']+'\)\)/g,'"/mock-route"'),{filename:name+'.js'});
}

console.log('Quiet UI preserves actions, accessible state, credentials flow, routes and critical warnings');
