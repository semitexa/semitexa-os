// Notes app: the signed-in person's note, handed over in #notes-data and saved
// back through POST /os/notes. Older versions kept one note in this browser's
// localStorage, readable by whoever signed in next on the device; that text is
// taken only when the server says this person may (the site's owner or an
// admin, or the desktop, with no note yet), and removed once saved.
var t=document.getElementById('n'), s=document.getElementById('saved'), K='semitexa-os-notes', tm, st, rt;
var D=JSON.parse(document.getElementById('notes-data').textContent);
// Saves go one at a time while the page is there. `wanted` is the text the
// person last left; `stored` the text the server last confirmed, or null when
// that is unknown (a save failed, and may or may not have been written). After
// each save the queue looks again: a text typed back to an earlier one while
// another save was on its way still goes. `going` is the save on its way;
// `device` the browser's old text, until one is saved.
var stored=D.text||'', wanted=stored, going=null, device=null;
// The last words of a closing window go beside a save on its way, and may come
// before it: the server keeps the one of this page with the higher number.
var page=Date.now().toString(36)+Math.random().toString(36).slice(2), turn=0;
// The double-submit CSRF token (the readable XSRF-TOKEN cookie), echoed as
// X-CSRF-Token: without it a signed-in POST is answered 403.
function csrfToken(){var m=document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);return m?decodeURIComponent(m[1]):'';}
// What cannot be put right from here stays on the page until a save succeeds.
function flash(text,ok,stays){
  s.setAttribute('aria-live',ok?'off':'assertive');
  s.textContent=text;s.classList.toggle('bad',!ok);s.classList.add('show');
  clearTimeout(tm);if(!stays) tm=setTimeout(function(){s.classList.remove('show')},ok?900:4000);
}
function post(save){
  // `account` is whose page this is: the cookies are of whoever is signed in by now.
  var body=JSON.stringify({text:save.text,adopt:save.adopt,account:D.account,page:page,turn:++turn});
  // keepalive outlives the page, so closing the window does not stop the last save. Such requests may carry
  // 64 KiB in all (bytes, not characters: a Cyrillic letter is two), so no other save asks for it, and a
  // longer note goes as a plain one.
  return fetch('/os/notes',{method:'POST',keepalive:save.last&&new TextEncoder().encode(body).length<60000,headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-Token':csrfToken()},body:body});
}
async function send(text,last){
  var save=going={text:text,adopt:text===device,last:!!last}, status=0, b={};
  clearTimeout(rt);
  try{
    var r=await post(save); status=r.status;
    b=await r.json();
  }catch(e){}
  if(going!==save) return; // a later one went in its place
  going=null;
  if(b.ok){
    stored=text;
    if(device!==null){device=null;forget();}
    flash(say('saved'),true);
  }else if(save.adopt&&status===409&&'text' in b){
    // There is a note by now, saved elsewhere since this page was made, or by a try whose answer
    // got lost. It is shown, and what was typed here meanwhile goes under it.
    device=null;stored=b.text;
    if(b.text===text) forget();
    else t.value=wanted=t.value===text?stored:stored+'\n\n'+t.value;
  }else{
    // It goes again: with the next edit, when the page is shown again or closed, and in a few seconds
    // by itself. Not by itself when nobody is signed in any more, or somebody else is: the text stays
    // in the box until its own account is back.
    var away=status===401||status===409;
    stored=null;
    flash(status===401?say('signed-out'):b.error||say(status?'not-saved':'offline',{status:status}),false,away);
    if(!away) rt=setTimeout(pump,5000);
    return;
  }
  pump();
}
function pump(){if(!going&&wanted!==stored) send(wanted);}
function forget(){try{localStorage.removeItem(K);localStorage.removeItem(K+'-for');}catch(e){}}
t.value=stored;
var local=null, taker=null; try{local=localStorage.getItem(K);taker=localStorage.getItem(K+'-for');}catch(e){}
if(local&&local===stored) forget(); // it was saved, and only the word about it got lost
else if(D.adoptDeviceNote&&local&&!t.value&&(!taker||taker===D.account)){
  // From here on the text is this account's: nobody else who opens Notes in this browser is offered it.
  try{localStorage.setItem(K+'-for',D.account);}catch(e){}
  t.value=wanted=device=local;
  // Whatever is saved first, the adopted text or an edit of it, ends the
  // browser copy: unknown, so even an emptied box is sent.
  stored=null;
  pump();
}
t.addEventListener('input',function(){clearTimeout(st);st=setTimeout(function(){wanted=t.value;pump();},500);});
// Closing the window within the half second, or while an earlier save is on
// its way, would lose the last edit: it goes at once. An earlier save that was
// not itself such a last one ends with the page, so its text goes again too.
function flush(){
  clearTimeout(st); wanted=t.value;
  var kept=going?(going.last?going.text:null):stored;
  if(wanted!==kept) send(wanted,true);
}
window.addEventListener('pagehide',flush);
document.addEventListener('visibilitychange',function(){
  if(document.visibilityState==='hidden') flush(); else pump();
});
t.focus();
