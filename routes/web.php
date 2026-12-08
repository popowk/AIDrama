<?php
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\StudioController;
use App\Http\Controllers\UpdateController;
use App\Http\Controllers\AssetController;
use App\Http\Middleware\RequireAdmin;
use App\Http\Middleware\RequireAccount;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\AccountAdminController;

Route::get('/login',[AccountController::class,'loginPage'])->name('login');
Route::post('/login',[AccountController::class,'login'])->middleware('throttle:5,1,account-login:')->name('login.submit');
Route::get('/register',[AccountController::class,'registerPage'])->middleware('throttle:20,1,account-register-page:')->name('register');
Route::post('/register',[AccountController::class,'register'])->middleware('throttle:5,1,account-register-submit:')->name('register.submit');
Route::middleware(RequireAccount::class)->group(function() {
    Route::post('/logout',function(Request $request) {
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect()->route('login');
    })->name('logout');
    Route::get('/',[StudioController::class,'index'])->name('home');
    Route::post('/projects',[StudioController::class,'create'])->name('project.create');
    Route::post('/projects/restore-backup',[StudioController::class,'restoreBackup'])->middleware('throttle:3,1,project.backup.restore:')->name('project.backup.restore');
    Route::get('/projects/{id}',[StudioController::class,'show'])->whereNumber('id')->name('project.show');
    Route::post('/projects/{id}/save',[StudioController::class,'update'])->whereNumber('id')->name('project.update');
    Route::post('/projects/{id}/storyboard/preview',[StudioController::class,'previewStoryboard'])->middleware('throttle:75,1,project.storyboard.preview:')->whereNumber('id')->name('project.storyboard.preview');
    Route::post('/projects/{id}/generate',[StudioController::class,'generate'])->whereNumber('id')->name('project.generate');
    Route::post('/projects/{id}/expand-storyboard',[StudioController::class,'expandStoryboard'])->whereNumber('id')->name('project.expand');
    Route::post('/projects/{id}/script-segments',[StudioController::class,'saveSegments'])->whereNumber('id')->name('project.segments.save');
    Route::get('/projects/{id}/generation/status',[StudioController::class,'generationStatus'])->whereNumber('id')->name('generation.status');
    Route::post('/projects/{id}/generation/retry',[StudioController::class,'retryGeneration'])
        ->middleware('throttle:6,1,generation.retry:')->whereNumber('id')->name('generation.retry');
    Route::post('/projects/{id}/snapshots/{snapshot}/restore',[StudioController::class,'restoreSnapshot'])
        ->middleware('throttle:4,1,project.snapshot.restore:')->whereNumber('id')->whereNumber('snapshot')->name('project.snapshot.restore');
    Route::post('/projects/{id}/generation/run',[StudioController::class,'runGeneration'])->middleware('throttle:10,1,generation.run:')->whereNumber('id')->name('generation.run');
    Route::post('/projects/{id}/shots/{shot}',[StudioController::class,'saveShot'])->whereNumber('id')->whereNumber('shot')->name('shot.save');
    Route::post('/projects/{id}/shots/{shot}/assets',[StudioController::class,'saveShotAssets'])
        ->middleware('throttle:90,1,shot.assets.save:')->whereNumber('id')->whereNumber('shot')->name('shot.assets.save');
    Route::post('/projects/{id}/shots/{shot}/assets/recognize',[StudioController::class,'recognizeShotAssets'])
        ->middleware('throttle:8,1,shot.assets.recognize:')->whereNumber('id')->whereNumber('shot')->name('shot.assets.recognize');
    Route::post('/projects/{id}/shots/{shot}/prompt',[StudioController::class,'prompt'])->middleware('throttle:12,1,shot.prompt:')->whereNumber('id')->whereNumber('shot')->name('shot.prompt');
    Route::get('/projects/{id}/shots/{shot}/materials',[StudioController::class,'downloadShotMaterials'])
        ->middleware('throttle:8,1,shot.materials:')->whereNumber('id')->whereNumber('shot')->name('shot.materials');
    Route::get('/projects/{id}/backup',[StudioController::class,'backup'])->middleware('throttle:3,1,project.backup:')->whereNumber('id')->name('project.backup');
    Route::get('/projects/{id}/export',[StudioController::class,'export'])->whereNumber('id')->name('project.export');
    Route::middleware(RequireAdmin::class)->group(function(){
        Route::get('/admin',[AccountAdminController::class,'index'])->name('admin.index');
        Route::get('/admin/groups',[AccountAdminController::class,'groups'])->name('admin.groups');
        Route::get('/admin/system',[UpdateController::class,'index'])->name('admin.system');
        Route::get('/admin/logs',[\App\Http\Controllers\DiagnosticController::class,'index'])->name('admin.logs');
        Route::post('/admin/logs/clear',[\App\Http\Controllers\DiagnosticController::class,'clear'])->middleware('throttle:10,1,admin.logs.clear:')->name('admin.logs.clear');
        Route::get('/updates',[UpdateController::class,'index'])->name('updates.index');
        Route::get('/updates/check',[UpdateController::class,'check'])->middleware('throttle:12,1,updates.check:')->name('updates.check');
        Route::get('/updates/libraries/check',[UpdateController::class,'checkLibraries'])
            ->middleware('throttle:12,1,updates.libraries.check:')->name('updates.libraries.check');
        Route::post('/updates/libraries/apply',[UpdateController::class,'applyLibrary'])
            ->middleware('throttle:8,1,updates.libraries.apply:')->name('updates.libraries.apply');
        Route::get('/updates/status',[UpdateController::class,'status'])->name('updates.status');
        Route::post('/updates/apply',[UpdateController::class,'apply'])->middleware('throttle:3,1,updates.apply:')->name('updates.apply');
        Route::get('/accounts',[AccountAdminController::class,'index'])->name('accounts.index');
        Route::post('/accounts/registration',[AccountAdminController::class,'registration'])->name('accounts.registration');
        Route::post('/accounts/groups',[AccountAdminController::class,'createGroup'])->name('accounts.groups.create');
        Route::post('/accounts/groups/{group}',[AccountAdminController::class,'renameGroup'])->whereNumber('group')->name('accounts.groups.rename');
        Route::post('/accounts/groups/{group}/limits',[AccountAdminController::class,'limits'])->whereNumber('group')->name('accounts.groups.limits');
        Route::post('/accounts/{account}/reset-password',[AccountAdminController::class,'resetPassword'])->middleware('throttle:5,1,account-reset:')->whereNumber('account')->name('accounts.password.reset');
        Route::post('/accounts/groups/{group}/model',[AccountAdminController::class,'model'])->whereNumber('group')->name('accounts.groups.model');
        Route::post('/accounts/groups/{group}/invite',[AccountAdminController::class,'invite'])->middleware('throttle:10,1,accounts.groups.invite:')->whereNumber('group')->name('accounts.groups.invite');
        Route::post('/accounts/invites/{invite}/revoke',[AccountAdminController::class,'revoke'])->whereNumber('invite')->name('accounts.invites.revoke');
        Route::post('/accounts/{account}',[AccountAdminController::class,'account'])->whereNumber('account')->name('accounts.save');
    });
    Route::get('/account/password',[AccountController::class,'passwordPage'])->name('account.password');
    Route::post('/account/password',[AccountController::class,'changePassword'])->middleware('throttle:5,1,account-password:')->name('account.password.save');
    Route::post('/settings/source',[AccountController::class,'source'])->name('settings.source');
    Route::get('/settings',[StudioController::class,'settings'])->name('settings');
    Route::post('/settings/models/detect',[StudioController::class,'detectModels'])
        ->middleware('throttle:12,1,settings.models.detect:')->name('settings.models.detect');
    Route::post('/settings',[StudioController::class,'saveSettings'])->name('settings.save');
    Route::post('/settings/prompts',[StudioController::class,'savePromptSettings'])->name('settings.prompts.save');
    Route::post('/settings/prompts/{kind}/reset',[StudioController::class,'resetPromptSettings'])
        ->where('kind','script|image|image_character|image_scene|image_prop|kling|seedance')->name('settings.prompts.reset');
    Route::post('/projects/{id}/assets/{asset}/archive',[AssetController::class,'archive'])
        ->whereNumber('id')->whereNumber('asset')->name('asset.archive');
    Route::post('/projects/{id}/assets/{asset}/restore',[AssetController::class,'restore'])
        ->whereNumber('id')->whereNumber('asset')->name('asset.restore');
    Route::post('/projects/{id}/assets/{asset}/prompt',[AssetController::class,'savePrompt'])
        ->whereNumber('id')->whereNumber('asset')->name('asset.prompt.save');
    Route::post('/projects/{id}/assets/{asset}/prompt/reset',[AssetController::class,'resetPrompt'])
        ->whereNumber('id')->whereNumber('asset')->name('asset.prompt.reset');
    Route::post('/projects/{id}/assets/{asset}/frame-ratio',[AssetController::class,'frameRatio'])
        ->whereNumber('id')->whereNumber('asset')->name('asset.frameRatio');
    Route::post('/projects/{id}/assets/{asset}/upload',[AssetController::class,'upload'])
        ->whereNumber('id')->whereNumber('asset')->name('asset.upload');
    Route::post('/projects/{id}/assets/{asset}/generate',[AssetController::class,'generate'])
        ->middleware('throttle:20,1,asset.generate:')->whereNumber('id')->whereNumber('asset')->name('asset.generate');
    Route::post('/projects/{id}/assets/{asset}/generate-reference',[AssetController::class,'generateReference'])
        ->middleware('throttle:20,1,asset.generate:')->whereNumber('id')->whereNumber('asset')->name('asset.generateReference');
    Route::post('/projects/{id}/assets/cleanup',[StudioController::class,'cleanupImages'])
        ->middleware('throttle:5,1,project.images.cleanup:')->whereNumber('id')->name('project.images.cleanup');
    Route::post('/projects/{id}/assets/status',[AssetController::class,'batchStatus'])
        ->middleware('throttle:60,1,asset.batchStatus:')->whereNumber('id')->name('asset.batchStatus');
    Route::get('/projects/{id}/assets/{asset}/status',[AssetController::class,'status'])
        ->whereNumber('id')->whereNumber('asset')->name('asset.status');
    Route::get('/projects/{id}/assets/{asset}/file',[AssetController::class,'file'])
        ->whereNumber('id')->whereNumber('asset')->name('asset.file');
    Route::get('/projects/{id}/assets/{asset}/thumbnail',[AssetController::class,'thumbnail'])
        ->whereNumber('id')->whereNumber('asset')->name('asset.thumbnail');
    Route::get('/projects/{id}/assets/{asset}/download',[AssetController::class,'download'])
        ->whereNumber('id')->whereNumber('asset')->name('asset.download');
});
