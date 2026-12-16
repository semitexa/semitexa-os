// Notes app: the signed-in person's note, handed over in #notes-data and saved
// back through POST /os/notes. Older versions kept one note in this browser's
// localStorage, readable by whoever signed in next on the device; that text is
// taken only when the server says this person may (the site's owner or an
// admin, or the desktop, with no note of their own yet), and removed once saved.
var t=document.getElementById('n'), s=document.getElementById('saved'), K='semitexa-os-notes', tm, st;
var D=JSON.parse(document.getElementById('notes-data').textContent);
// The double-submit CSRF token (the readable XSRF-TOKEN cookie), echoed as
// X-CSRF-Token: without it a signed-in POST is answered 403.
function csrfToken(){var m=document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);return m?decodeURIComponent(m[1]):'';}
function flash(text,ok){s.textContent=text;s.style.color=ok?'':'#f87171';s.classList.add('show');clearTimeout(tm);tm=setTimeout(function(){s.classList.remove('show')},ok?900:4000);}
async function save(text,after){
  try{
    var r=await fetch('/os/notes',{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-Token':csrfToken()},body:JSON.stringify({text:text})});
    if(r.status===401){window.top.location.reload();return;}
    var b=await r.json().catch(function(){return {ok:false};});
    if(b.ok){flash('saved',true);if(after)after();}else{flash(b.error||('not saved ('+r.status+')'),false);}
  }catch(e){flash('not saved: offline',false);}
}
t.value=D.text||'';
var local=null; try{local=localStorage.getItem(K);}catch(e){}
if(D.adoptDeviceNote&&local&&!t.value){
  t.value=local;
  save(local,function(){try{localStorage.removeItem(K);}catch(e){}});
}
t.addEventListener('input',function(){clearTimeout(st);st=setTimeout(function(){save(t.value);},500);});
t.focus();
