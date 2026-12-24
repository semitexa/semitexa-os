// Notes app: the signed-in person's note, handed over in #notes-data and saved
// back through POST /os/notes. Older versions kept one note in this browser's
// localStorage, readable by whoever signed in next on the device; that text is
// taken only when the server says this person may (the site's owner or an
// admin, or the desktop, with no note yet), and removed once saved.
var t=document.getElementById('n'), s=document.getElementById('saved'), K='semitexa-os-notes', tm, st, rt;
var D=JSON.parse(document.getElementById('notes-data').textContent);
// Saves go one at a time, so they reach the server in the order they were
// sent. `wanted` is the text the person last left; `stored` the text the
// server last confirmed, or null when that is unknown (a save failed, and may
// or may not have been written). After each save the queue looks again: a text
// typed back to an earlier one while another save was on its way still goes.
var stored=D.text||'', wanted=stored, inflight=false, afterSaved=null;
// The double-submit CSRF token (the readable XSRF-TOKEN cookie), echoed as
// X-CSRF-Token: without it a signed-in POST is answered 403.
function csrfToken(){var m=document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);return m?decodeURIComponent(m[1]):'';}
function flash(text,ok){s.textContent=text;s.style.color=ok?'':'#f87171';s.classList.add('show');clearTimeout(tm);tm=setTimeout(function(){s.classList.remove('show')},ok?900:4000);}
function post(text,keepalive){
  var body=JSON.stringify({text:text});
  // A keepalive request may carry at most 64 KiB (bytes, not characters: a
  // Cyrillic letter is two); a longer note goes as a plain one.
  return fetch('/os/notes',{method:'POST',keepalive:!!keepalive&&new TextEncoder().encode(body).length<60000,headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-Token':csrfToken()},body:body});
}
async function pump(){
  if(inflight||wanted===stored) return;
  var text=wanted, ok=false; inflight=true;
  try{
    var r=await post(text);
    if(r.status===401){window.top.location.reload();return;}
    var b=await r.json().catch(function(){return {ok:false};});
    if(b.ok){ok=true;stored=text;if(afterSaved){afterSaved();afterSaved=null;}flash(say('saved'),true);}
    else{stored=null;flash(b.error||say('not-saved',{status:r.status}),false);}
  }catch(e){stored=null;flash(say('offline'),false);}
  finally{inflight=false;}
  // After a failed save, try again in a few seconds (or at the next edit, the
  // close, or the page shown again): the box must not stay out of step.
  if(ok) pump(); else{clearTimeout(rt);rt=setTimeout(pump,5000);}
}
function want(text){wanted=text;pump();}
t.value=stored;
var local=null; try{local=localStorage.getItem(K);}catch(e){}
if(D.adoptDeviceNote&&local&&!t.value){
  t.value=local;
  // Whatever is saved first, the adopted text or an edit of it, ends the
  // browser copy: unknown, so even an emptied box is sent.
  stored=null;
  afterSaved=function(){try{localStorage.removeItem(K);}catch(e){}};
  want(local);
}
t.addEventListener('input',function(){clearTimeout(st);st=setTimeout(function(){want(t.value);},500);});
// Closing the window within the half second would lose the last edit: send it
// with keepalive, which outlives the page. It takes its place in the queue
// like any save: never beside one on its way (that one's follow-up sends the
// edit if the page is still there), and a page shown again before it lands
// waits for it, so a later save never goes out beside it.
function flush(){
  clearTimeout(st); wanted=t.value;
  if(inflight||wanted===stored) return;
  var text=wanted; inflight=true;
  post(text,true)
    .then(function(r){return r.json().catch(function(){return {ok:false};});})
    .then(function(b){stored=b.ok?text:null;if(b.ok&&afterSaved){afterSaved();afterSaved=null;}})
    .catch(function(){stored=null;})
    .finally(function(){inflight=false;pump();});
}
window.addEventListener('pagehide',flush);
document.addEventListener('visibilitychange',function(){
  if(document.visibilityState==='hidden') flush(); else pump();
});
t.focus();
