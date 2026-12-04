@extends('layout')
@section('title','项目')
@section('content')
<div class="headline"><h1>项目</h1></div>
<div class="columns">
<section class="panel create"><h2>新建项目</h2><form method="post" action="{{ route('project.create') }}" class="form-stack">@csrf
<label>项目名称<input name="name" required maxlength="191" placeholder="例如：悟空八戒的大棚监控故事"></label>
<div class="inline-fields">
<label>参考风格库
<select name="style_preset" id="new-project-style-preset">
@foreach($stylePresets as $key=>$entry)
<option value="{{ $key }}" @selected($key==='guofeng_3d')>{{ $entry['label'] }}</option>
@endforeach
</select></label>
<label id="new-project-custom-style" hidden>自定义画风名称<input name="style" id="new-project-style-name" value="" maxlength="191" placeholder="例如：原创武侠3D动画" disabled></label>
</div>

<div class="inline-fields">
<label>项目画幅
<select name="frame_ratio"><option value="landscape" selected>横屏 16:9</option><option value="portrait">竖屏 9:16</option></select></label>
<label>单镜头最长<select name="shot_limit"><option value="15" selected>15 秒</option><option value="30">30 秒</option></select></label>
<label>视频创作模式<select name="video_mode">
<option value="short" selected>短视频</option>
<option value="story">故事片</option>
</select></label>
<label>背景音乐<select name="allow_background_music">
<option value="0" selected>不生成背景音乐</option>
<option value="1">允许背景音乐</option>
</select></label>
</div>

<label>创作形式<select name="script_mode"><option value="auto" selected>自动识别</option><option value="talking">纯口播</option><option value="mixed">文案＋口播</option></select></label>
<label>原稿类型<select name="input_kind" id="new-input-kind"><option value="script">完整剧本</option><option value="storyboard">分镜表格（先扩写）</option></select></label>
<div id="new-script-pane"><label>完整剧本<textarea name="script" rows="12" maxlength="100000" required placeholder="粘贴完整剧本、台词和场景描述"></textarea></label></div>
<div id="new-storyboard-pane" hidden><label>粘贴分镜表格<textarea name="storyboard_source" rows="12" maxlength="100000" placeholder="镜号 | 画面 | 台词 | 字幕"></textarea></label>
<small class="muted">Excel / Markdown · 最多 40 镜</small></div>
<button class="button primary wide" type="submit">创建项目</button></form></section>
<section class="panel"><div class="section-heading"><h2>最近的项目</h2><span class="muted">{{ $projects->total() }} 个</span></div>
<details><summary class="small muted">恢复项目备份</summary><form method="post" action="{{ route('project.backup.restore') }}" enctype="multipart/form-data" class="form-stack">@csrf<label>完整项目 ZIP<input type="file" name="backup" accept=".zip,application/zip" required></label><p class="hint">最大 256MB，受服务器上传限制。不覆盖现有项目。</p><button class="button outline" type="submit">恢复为新项目</button></form></details>
@if($projects->count())
<div class="project-list">
@foreach($projects as $p)
<a class="project-row" href="{{ route('project.show',$p->id) }}"><div class="project-mark">▤</div><div class="grow"><strong>{{ $p->name }}</strong><small>{{ $p->style }} · 最长 {{ $p->shot_limit }} 秒 · {{ $p->updated_at }}</small></div><span class="status">{{ ['draft'=>'待制作','generating'=>'生成中','ready'=>'已生成','error'=>'需重试'][$p->status]??$p->status }}</span><span class="arrow">›</span></a>
@endforeach
</div><div class="pager">{{ $projects->links() }}</div>
@else<div class="empty">暂无项目</div>@endif
</section></div>
<script>
const newKind=document.getElementById('new-input-kind');
if(newKind){
  const syncNewSource=()=>{
    const isTable=newKind.value==='storyboard';
    document.getElementById('new-script-pane').hidden=isTable;
    document.getElementById('new-storyboard-pane').hidden=!isTable;
    document.querySelector('#new-script-pane textarea').required=!isTable;
    document.querySelector('#new-storyboard-pane textarea').required=isTable;
  };
  newKind.addEventListener('change',syncNewSource);
  syncNewSource();
}
const newStyleOptions=@json(collect($stylePresets)->map(fn($entry)=>['label'=>$entry['label'],'summary'=>$entry['summary']??''])->all());
document.getElementById('new-project-style-preset')?.addEventListener('change',event=>{
  const selected=newStyleOptions[event.target.value];
  if(!selected)return;
  const isCustom=event.target.value==='custom';
  const label=document.getElementById('new-project-custom-style');
  const input=document.getElementById('new-project-style-name');
  label.hidden=!isCustom;
  input.disabled=!isCustom;
  input.required=isCustom;
});
</script>
@endsection
