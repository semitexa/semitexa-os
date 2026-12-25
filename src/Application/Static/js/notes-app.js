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
// `copy` the text in the browser this page answers for, the old one or its own
// last words, until they are saved; `adopts` until the server has said what
// became of the old one.
var stored=D.text||'', wanted=stored, going=null, copy=null, adopts=false;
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
// keepalive outlives the page, so closing the window does not stop the last save. Such requests may carry
// 64 KiB in all (bytes, not characters: a Cyrillic letter is two), so no other save asks for it, and a
// longer note goes as a plain one. `alive` is what those on their way carry.
var ROOM=60000, alive=0;
function size(text){return new TextEncoder().encode(JSON.stringify(text)).length;}
// The text that a page closed now need not send: it is stored, or on its way without the page.
function kept(){return going?(going.last?going.text:null):stored;}
// What would go with the window: words that could not be saved, and a note for which a closing page has no room.
// The desktop asks before it closes a window whose page says so (app-window-unsaved.js).
function mark(){document.documentElement.toggleAttribute('data-unsaved',stored===null||(t.value!==kept()&&alive+size(t.value)>=ROOM));}
function post(save){
  // `account` is whose page this is: the cookies are of whoever is signed in by now.
  var body=JSON.stringify({text:save.text,adopt:save.adopt,account:D.account,page:page,turn:++turn}), bytes=save.last?size(save.text):0;
  alive+=bytes;
  return fetch('/os/notes',{method:'POST',keepalive:save.last,headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-Token':csrfToken()},body:body})
    .finally(function(){alive-=bytes;});
}
async function send(text,last){
  var save=going={text:text,adopt:adopts,last:!!last&&size(text)<ROOM}, status=0, b={};
  clearTimeout(rt);
  try{
    var r=await post(save); status=r.status;
    b=(await r.json())||{};
  }catch(e){}
  if(going!==save) return; // a later one went in its place
  going=null;
  if(b.ok){
    stored=text;adopts=false;
    forget();
    flash(say('saved'),true);
  }else if(save.adopt&&status===409&&'text' in b){
    // There is a note by now, saved elsewhere since this page was made.
    adopts=false;
    under(b.text,t.value);
  }else if(status===422&&wanted!==text){
    // That one was too long. What is in the box by now is another text.
    stored=null;
  }else{
    // It goes again: with the next edit, when the page is shown again or closed, and in a few seconds
    // by itself. Not by itself when nobody is signed in any more, or somebody else is, and the text stays
    // in the box until its own account is back; nor when it is too long as it is.
    var waits=status===401||status===409||status===422;
    stored=null;
    flash(status===401?say('signed-out'):b.error||say(status?'not-saved':'offline',{status:status}),false,waits);
    if(!waits) rt=setTimeout(pump,5000);
    mark();
    return;
  }
  pump();
}
function pump(){if(!going&&wanted!==stored) send(wanted);mark();}
// Another window of theirs that was closed meanwhile may have left its last words there: they wait for the next page.
function forget(){
  try{if(localStorage.getItem(K)===copy){localStorage.removeItem(K);localStorage.removeItem(K+'-for');}}catch(e){}
  copy=null;
}
/** Leaves a text in the browser for this account alone: first whose it is, in case there is no room for the text. */
function leave(text){try{localStorage.setItem(K+'-for',D.account);localStorage.setItem(K,text);}catch(e){}}
// The note there is, with the browser's text or what became of it under it, unless it has those lines already.
function under(note,text){
  stored=note;
  t.value=wanted=!text||('\n'+note+'\n').indexOf('\n'+text+'\n')>=0?note:note?note+'\n\n'+text:text;
  if(wanted===stored) forget();
}
t.value=stored;
var local=null, taker=null; try{local=localStorage.getItem(K);taker=localStorage.getItem(K+'-for');}catch(e){}
if(local&&(local===stored||(taker?taker===D.account:D.adoptDeviceNote))){
  // From here on the text is this account's: nobody else who opens Notes in this browser is offered it.
  leave(copy=local);
  adopts=D.adoptDeviceNote;
  // A note there is already means that a page before this one had the text, and closed before it heard what became of it.
  if(!adopts) under(stored,local);
  // Whatever is saved first, the adopted text or an edit of it, ends the browser copy.
  else t.value=wanted=local;
  pump();
}
t.addEventListener('input',function(){mark();clearTimeout(st);st=setTimeout(function(){wanted=t.value;pump();},500);});
// Closing the window within the half second, or while an earlier save is on
// its way, would lose the last edit: it goes at once. An earlier save that was
// not itself such a last one ends with the page, so its text goes again too.
function flush(){
  clearTimeout(st); wanted=t.value;
  // A page that closes hears no answer. In case it is that there is another note, the next page finds these words here.
  if(adopts) leave(copy=wanted);
  if(wanted!==kept()) send(wanted,true);
}
window.addEventListener('pagehide',flush);
document.addEventListener('visibilitychange',function(){
  if(document.visibilityState==='hidden') flush(); else pump();
});
t.focus();
