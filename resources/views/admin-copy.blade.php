<script>
document.querySelectorAll('[data-copy-input]').forEach(button=>button.addEventListener('click',async()=>{
    const input=document.getElementById(button.dataset.copyInput);
    if(!input)return;
    try{await navigator.clipboard.writeText(input.value);button.textContent='已复制';}
    catch(e){input.select();}
}));
</script>
