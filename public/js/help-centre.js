(() => {
 const input=document.getElementById('helpSearch');
 const articles=[...document.querySelectorAll('.help-article')];
 const groups=[...document.querySelectorAll('.help-group')];
 const count=document.getElementById('searchCount');
 const empty=document.getElementById('noResults');
 const normalise=s=>s.toLocaleLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g,'');
 document.querySelectorAll('.article-toggle').forEach(button=>{
  button.addEventListener('click',()=>{
   const body=button.nextElementSibling;
   const opening=button.getAttribute('aria-expanded')!=='true';
   button.setAttribute('aria-expanded',String(opening));
   body.hidden=!opening;
   button.querySelector('b').textContent=opening?'−':'＋';
  });
 });
 input.addEventListener('input',()=>{
  const q=normalise(input.value.trim());
  let visible=0;
  articles.forEach(article=>{
   const match=!q||normalise(article.textContent+' '+article.dataset.search).includes(q);
   article.hidden=!match;
   if(match){visible++;if(q){const body=article.querySelector('.article-body');body.hidden=false;article.querySelector('button').setAttribute('aria-expanded','true');article.querySelector('b').textContent='−';}}
  });
  groups.forEach(group=>group.hidden=!group.querySelector('.help-article:not([hidden])'));
  empty.hidden=visible!==0;
  count.textContent=q?visible+' matching article'+(visible===1?'':'s'):'Browse the topics below or search by a word or phrase.';
 });
 document.addEventListener('keydown',event=>{
  if(event.key==='/'&&!['INPUT','TEXTAREA'].includes(document.activeElement.tagName)&&!event.ctrlKey&&!event.metaKey){event.preventDefault();input.focus();}
  if(event.key==='Escape'&&document.activeElement===input){input.value='';input.dispatchEvent(new Event('input'));input.blur();}
 });
})();