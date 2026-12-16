// Notes app: the signed-in person's note, handed over in #notes-data and saved
// back through POST /os/notes. Older versions kept one note in this browser's
// localStorage, readable by whoever signed in next on the device; that text is
// taken only when the server says this person may (the site's owner or an
// admin, or the desktop, with no note yet), and removed once saved.
var t=document.getElementById('n'), s=document.getElementById('saved'), K='semitexa-os-notes', tm, st;
var D=JSON.parse(document.getElementById('notes-data').textContent);
// One save in flight at a time, and the newest text always goes last: two
// overlapping POSTs could land out of order and leave the older text kept.
var sent=null, unsaved=null, inflight=false, afterSaved=null;
// The double-submit CSRF token (the readable XSRF-TOKEN cookie), echoed as
// X-CSRF-Token: without it a signed-in POST is answered 403.
function csrfToken(){var m=document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);return m?decodeURIComponent(m[1]):'';}
function flash(text,ok){s.textContent=text;s.style.color=ok?'':'#f87171';s.classList.add('show');clearTimeout(tm);tm=setTimeout(function(){s.classList.remove('show')},ok?900:4000);}
function post(text,keepalive){
  return fetch('/os/notes',{method:'POST',keepalive:!!keepalive,headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-Token':csrfToken()},body:JSON.stringify({text:text})});
}
async function pump(){
  if(inflight||unsaved===null) return;
  var text=unsaved; unsaved=null; inflight=true;
  try{
    var r=await post(text);
    if(r.status===401){window.top.location.reload();return;}
    var b=await r.json().catch(function(){return {ok:false};});
    if(b.ok){sent=text;flash('saved',true);if(afterSaved){afterSaved();afterSaved=null;}}
    else{if(unsaved===null)unsaved=text;flash(b.error||('not saved ('+r.status+')'),false);}
  }catch(e){if(unsaved===null)unsaved=text;flash('not saved: offline',false);}
  finally{inflight=false;}
  // A failed save waits for the next edit or the close; a newer one goes now.
  if(unsaved!==null&&unsaved!==text) pump();
}
function save(text){unsaved=text;pump();}
t.value=D.text||''; sent=t.value;
var local=null; try{local=localStorage.getItem(K);}catch(e){}
if(D.adoptDeviceNote&&local&&!t.value){
  t.value=local;
  afterSaved=function(){try{localStorage.removeItem(K);}catch(e){}};
  save(local);
}
t.addEventListener('input',function(){clearTimeout(st);st=setTimeout(function(){save(t.value);},500);});
// Closing the window within the half second, or after a failed save, would lose
// the last edit: send it with keepalive, which outlives the page.
function flush(){clearTimeout(st);if(t.value!==sent){try{post(t.value,true);}catch(e){}}}
window.addEventListener('pagehide',flush);
document.addEventListener('visibilitychange',function(){if(document.visibilityState==='hidden')flush();});
t.focus();
