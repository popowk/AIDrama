'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const read=path=>fs.readFileSync(path,'utf8');
const head=read('resources/views/theme-head.blade.php');
const control=read('resources/views/theme-control.blade.php');
const css=read('public/app.css');
const script=head.match(/<script>([\s\S]*?)<\/script>/)[1];
const key='aidrama.theme';

function setup({stored=null,dark=true,denyStorage=false,legacyMedia=false,noMedia=false}={}){
    const attrs={}, documentListeners={},windowListeners={},mediaListeners={};
    let saved=stored;
    const select={
        value:'system',listeners:{},
        addEventListener(event,callback){this.listeners[event]=callback;},
        choose(value){this.value=value;this.listeners.change();}
    };
    const media={
        matches:dark,
        change(value){this.matches=value;mediaListeners.change?.();},
    };
    if(legacyMedia)media.addListener=fn=>{mediaListeners.change=fn;};
    else media.addEventListener=(event,fn)=>{mediaListeners[event]=fn;};
    const document={
        documentElement:{setAttribute(name,value){attrs[name]=value;}},
        querySelectorAll(selector){assert.equal(selector,'[data-theme-select]');return [select];},
        addEventListener(event,fn){documentListeners[event]=fn;}
    };
    const window={
        matchMedia:noMedia?undefined:(query=>{assert.equal(query,'(prefers-color-scheme: dark)');return media;}),
        localStorage:{
            getItem(k){assert.equal(k,key);if(denyStorage)throw Error('blocked');return saved;},
            setItem(k,v){assert.equal(k,key);if(denyStorage)throw Error('blocked');saved=v;}
        },
        addEventListener(event,fn){windowListeners[event]=fn;}
    };
    vm.runInNewContext(script,{document,window});
    const result={attrs,select,media,get stored(){return saved;},
        external(value){saved=value;windowListeners.storage({key});}};
    // Verify the theme is resolved BEFORE DOMContentLoaded / stylesheet paint.
    assert.ok(['light','dark'].includes(attrs['data-theme']));
    documentListeners.DOMContentLoaded();
    return result;
}

const automatic=setup({dark:false});
assert.equal(automatic.attrs['data-theme'],'light');
assert.equal(automatic.select.value,'system');
automatic.media.change(true);
assert.equal(automatic.attrs['data-theme'],'dark');
automatic.select.choose('light');
assert.equal(automatic.stored,'light');
automatic.media.change(true);
assert.equal(automatic.attrs['data-theme'],'light','manual selection wins over system');
automatic.select.choose('dark');
automatic.media.change(false);
assert.equal(automatic.attrs['data-theme'],'dark');
automatic.select.choose('system');
assert.equal(automatic.attrs['data-theme'],'light');
assert.equal(automatic.stored,'system');
automatic.external('dark');
assert.equal(automatic.attrs['data-theme'],'dark');
assert.equal(automatic.select.value,'dark','cross-tab settings sync');
automatic.external(null);
assert.equal(automatic.attrs['data-theme'],'light');
assert.equal(automatic.select.value,'system');

const persisted=setup({stored:'dark',dark:false});
assert.equal(persisted.attrs['data-theme'],'dark');
assert.equal(persisted.select.value,'dark');
const blocked=setup({denyStorage:true,dark:false});
blocked.select.choose('dark');
assert.equal(blocked.attrs['data-theme'],'dark','storage denial cannot disable theme switching');
const legacy=setup({legacyMedia:true,stored:'invalid',dark:false});
assert.equal(legacy.attrs['data-theme'],'light');
legacy.media.change(true);
assert.equal(legacy.attrs['data-theme'],'dark');
assert.equal(setup({noMedia:true}).attrs['data-theme'],'dark');

for(const page of ['layout','login','register']){
    const html=read('resources/views/'+page+'.blade.php');
    assert.ok(html.includes("@include('theme-head')"));
    assert.ok(html.indexOf("@include('theme-head')")<html.indexOf('rel="stylesheet"'),'theme is set before CSS');
    assert.ok(html.includes("@include('theme-control')"));
    assert.ok(!/@\w+@include\('theme-control'\)/.test(html),'Blade theme include must not be joined to a preceding directive');
}
for(const value of ['system','light','dark'])assert.ok(control.includes('value="'+value+'"'));
assert.ok(control.includes('aria-label="界面主题"'));

const darkRule=css.match(/^:root\{([^}]+)\}/)[1];
const lightRule=css.match(/:root\[data-theme="light"\]\{([^}]+)\}/)[1];
assert.ok(darkRule.includes('color-scheme:dark'));
assert.ok(lightRule.includes('color-scheme:light'));
assert.ok(css.includes('@media(prefers-color-scheme:light){:root:not([data-theme])'));
const tokens=rule=>new Set([...rule.matchAll(/(--[\w-]+):/g)].map(x=>x[1]));
assert.deepEqual([...tokens(darkRule)].sort(),[...tokens(lightRule)].sort(),'all dark palette tokens have a light counterpart');
for(const token of ['--panel-bg','--field-bg','--shot-bg','--prompt-bg','--modal-bg','--image-bg','--danger-bg','--success-bg','--selected-bg']){
    assert.ok(css.includes('var('+token+')'),'missing themed component: '+token);
}
assert.ok(!css.slice(css.indexOf('*{box-sizing')).match(/#[0-9a-fA-F]{3,8}\b|rgba?\([^)]*\)/),'component rules must use theme tokens instead of hard-coded dark colors');
console.log('System, manual, persistence, storage fallback, cross-tab sync and comprehensive palette coverage passed');
