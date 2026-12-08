@extends('layout')
@section('title','错误日志 · 管理')
@section('content')
@include('admin-nav',['section'=>'system'])
<section class="panel admin-panel">
    <div class="section-heading">
        <h2>错误日志 <small class="muted">{{ $logs->total() }}</small></h2>
        <div class="button-row">
            <a href="{{ route('admin.system') }}" class="button outline">返回系统</a>
            <form method="post" action="{{ route('admin.logs.clear') }}">@csrf
                <input type="hidden" name="scope" value="expired"><button class="button outline">清理 7 天前</button>
            </form>
            <form method="post" action="{{ route('admin.logs.clear') }}" onsubmit="return confirm('清空全部诊断日志？此操作不可撤销。')">@csrf
                <input type="hidden" name="scope" value="all"><button class="button outline">清空日志</button>
            </form>
        </div>
    </div>
    @php($categories=['model_discovery'=>'模型检测','generation'=>'剧本/分镜','image'=>'图片生成','system_update'=>'系统更新','application'=>'程序异常'])
    <form class="admin-filters" action="{{ route('admin.logs') }}" method="get">
        <input type="search" name="q" value="{{ $query }}" placeholder="诊断编号 / 异常类型" aria-label="搜索错误日志" maxlength="100">
        <select name="category" aria-label="错误分类">
            <option value="">全部分类</option>
            @foreach($categories as $key=>$label)<option value="{{ $key }}" @selected($key===$category)>{{ $label }}</option>@endforeach
        </select>
        <button class="button outline">筛选</button>
        @if($query!==''||$category!=='')<a href="{{ route('admin.logs') }}" class="button outline">清除</a>@endif
    </form>
    <p class="muted small">自动保留最近 7 天、最多 1000 条诊断；不记录密钥、正文或剧本。</p>
    @if($unavailable)<p class="notice danger">诊断日志不可读写，请检查私有日志目录权限。</p>@endif
    @forelse($logs as $log)
        <details class="admin-user">
            <summary class="admin-log-grid">
                <span>{{ date('m-d H:i:s',$log['time']) }}</span>
                <strong>{{ $categories[$log['category']]??'程序异常' }}</strong>
                <code>{{ $log['incident'] }}</code>
                <span>{{ $log['exception']?:($log['http_status']?'HTTP '.$log['http_status']:'请求失败') }}</span>
                <span class="admin-edit-label">详情</span>
            </summary>
            <div class="admin-edit-area">
                <div class="admin-log-detail">
                    @foreach(['incident'=>'诊断编号','category'=>'分类','kind'=>'任务类别','stage'=>'失败阶段','exception'=>'异常类型','source'=>'异常位置','component'=>'请求组件','hint'=>'异常分类','php'=>'PHP','curl'=>'libcurl','curl_errno'=>'cURL 错误码','http_status'=>'HTTP 状态','sql_state'=>'SQLSTATE','project_id'=>'项目 ID','job_id'=>'任务 ID','asset_id'=>'素材 ID'] as $field=>$label)
                        @if(!empty($log[$field]))<div><small class="muted">{{ $label }}</small><code>{{ $log[$field] }}</code></div>@endif
                    @endforeach
                </div>
                @if($log['legacy'])<p class="muted small">旧 Laravel 日志中的只读诊断记录，不在本页清理范围内。</p>@endif
                <input type="text" readonly id="diagnostic-{{ $loop->index }}" value="{{ json_encode($log,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE) }}" aria-label="脱敏诊断信息">
                <button type="button" class="button outline" data-copy-input="diagnostic-{{ $loop->index }}">复制诊断</button>
            </div>
        </details>
    @empty
        <p class="empty">{{ $query!==''?'没有匹配的诊断记录':'暂无错误日志' }}</p>
    @endforelse
    {{ $logs->links() }}
</section>
@include('admin-copy')
@endsection
