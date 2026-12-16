// Notes app: the signed-in person's note, handed over in #notes-data and saved
// back through POST /os/notes. Older versions kept one note in this browser's
// localStorage, readable by whoever signed in next on the device; that text is
// taken only when the server says this person may (the site's owner or an
// admin, or the desktop, with no note yet), and removed once saved.
var t=document.getElementById('n'), s=document.getElementById('saved'), K='semitexa-os-notes', tm, st;
var D=JSON.parse(document.getElementById('notes-data').textContent);
// One save in flight at a time; `wanted` is the text the person last left,
// `stored` the last one the server confirmed. After every save the queue looks
// again, so a text typed back to what was stored before is still sent when a
// different save went out in between. Each save carries this page's id and a
// rising number, and the server drops one older than the note it keeps: the
// last edit sent with keepalive on close may overlap a save still on its way.
var PAGE=Math.random().toString(36).slice(2)+Date.now().toString(36), seq=0;
var stored=D.text||'', wanted=stored, inflight=false, afterSaved=null;
// The double-submit CSRF token (the readable XSRF-TOKEN cookie), echoed as
// X-CSRF-Token: without it a signed-in POST is answered 403.
function csrfToken(){var m=document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);return m?decodeURIComponent(m[1]):'';}
function flash(text,ok){s.textContent=text;s.style.color=ok?'':'#f87171';s.classList.add('show');clearTimeout(tm);tm=setTimeout(function(){s.classList.remove('show')},ok?900:4000);}
function post(text,keepalive){
  seq++;
  return fetch('/os/notes',{method:'POST',keepalive:!!keepalive,headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-Token':csrfToken()},body:JSON.stringify({text:text,page:PAGE,seq:seq})});
}
async function pump(){
  if(inflight||wanted===stored) return;
  var text=wanted, ok=false; inflight=true;
  try{
    var r=await post(text);
    if(r.status===401){window.top.location.reload();return;}
    var b=await r.json().catch(function(){return {ok:false};});
    if(b.ok){ok=true;stored=text;flash('saved',true);if(afterSaved){afterSaved();afterSaved=null;}}
    else{flash(b.error||('not saved ('+r.status+')'),false);}
  }catch(e){flash('not saved: offline',false);}
  finally{inflight=false;}
  // A failed save waits for the next edit, the close, or the page shown again.
  if(ok) pump();
}
function want(text){wanted=text;pump();}
t.value=stored;
var local=null; try{local=localStorage.getItem(K);}catch(e){}
if(D.adoptDeviceNote&&local&&!t.value){
  t.value=local;
  afterSaved=function(){try{localStorage.removeItem(K);}catch(e){}};
  want(local);
}
t.addEventListener('input',function(){clearTimeout(st);st=setTimeout(function(){want(t.value);},500);});
// Closing the window within the half second, or while a save is on its way,
// would lose the last edit: send it with keepalive, which outlives the page.
function flush(){
  clearTimeout(st); wanted=t.value;
  if(wanted!==stored||inflight){try{post(wanted,true);}catch(e){}}
}
window.addEventListener('pagehide',flush);
document.addEventListener('visibilitychange',function(){
  if(document.visibilityState==='hidden') flush(); else pump();
});
t.focus();
