<div class="admin-heading">
    <h1>管理</h1>
    <nav class="admin-tabs" aria-label="管理导航">
        @foreach(['users'=>['admin.index','用户'],'groups'=>['admin.groups','分组'],'system'=>['admin.system','系统']] as $key=>$item)
            <a href="{{ route($item[0]) }}" @if($section===$key) aria-current="page" @endif>{{ $item[1] }}</a>
        @endforeach
    </nav>
</div>
