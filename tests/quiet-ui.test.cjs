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
console.log('Quiet UI preserves actions, accessible state, credentials flow, routes and critical warnings');
