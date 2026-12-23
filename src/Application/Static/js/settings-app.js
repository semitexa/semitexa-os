// Settings app: assistant and user names, and the account's own password.
// The saved names arrive in #settings-names, a JSON data block the handler
// fills; the password form is there only for a signed-in account.
var NAMES=JSON.parse(document.getElementById('settings-names').textContent);
var A0=NAMES.assistant, U0=NAMES.user;
// The double-submit CSRF token (the readable XSRF-TOKEN cookie), echoed as
// X-CSRF-Token: without it a signed-in POST was answered 403.
function csrfToken(){var m=document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);return m?decodeURIComponent(m[1]):'';}
var an=document.getElementById('assistant'), un=document.getElementById('user'), save=document.getElementById('save'), hint=document.getElementById('hint');
// A member's Settings has no names section: only the password form below.
if(save){
function setHint(msg, cls){ hint.textContent=msg||''; hint.className='hint'+(cls?' '+cls:''); }
async function persist(){
  var a=(an.value||'').trim(), u=(un.value||'').trim();
  if(!a){ setHint('An assistant name is required.', 'err'); an.focus(); return; }
  var body={};
  if(a!==A0) body.assistantName=a;
  if(u && u!==U0) body.userName=u;
  if(Object.keys(body).length===0){ setHint('Nothing changed.', ''); return; }
  save.disabled=true; setHint('Saving…', '');
  try{
    var r=await fetch('/os/preferences',{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-Token':csrfToken()},body:JSON.stringify(body)});
    var d=await r.json();
    if(d.ok){
      A0=d.assistant_name; U0=d.user_name; an.value=d.assistant_name; un.value=d.user_name;
      setHint('Saved.', 'ok');
      try{ window.parent.postMessage({type:'os:prefs-changed', assistantName:d.assistant_name, userName:d.user_name}, '*'); }catch(e){}
    } else {
      setHint(d.error||'Could not save.', 'err');
    }
  }catch(e){ setHint(e.message||'Could not save.', 'err'); }
  save.disabled=false;
}
save.addEventListener('click', persist);
[an, un].forEach(function(el){ el.addEventListener('keydown', function(e){ if(e.key==='Enter'){ e.preventDefault(); persist(); } }); });
}

// Password: POST /os/password. A refusal names the field (422 {errors}), the
// limit answers 429 with Retry-After, a lapsed session 401.
var pform=document.getElementById('password-form');
if(pform){
  var phint=document.getElementById('password-hint'), pbtn=document.getElementById('change-password');
  var setPHint=function(msg, cls){ phint.textContent=msg||''; phint.className='hint'+(cls?' '+cls:''); };
  pform.addEventListener('submit', async function(e){
    e.preventDefault();
    var body={
      currentPassword:document.getElementById('current-password').value,
      newPassword:document.getElementById('new-password').value,
      repeatPassword:document.getElementById('repeat-password').value
    };
    pbtn.disabled=true; setPHint('Changing…', '');
    try{
      var r=await fetch('/os/password',{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-Token':csrfToken()},body:JSON.stringify(body)});
      var d={}; try{ d=await r.json(); }catch(_){}
      if(r.ok && d.ok){
        pform.reset();
        // Changed, but this session could not go on with it: sign in with the new one.
        if(d.signInAgain){ setPHint('Password changed. Sign in with it again.', 'ok'); window.top.location.href='/os'; return; }
        setPHint('Password changed.', 'ok');
        // The console was closed to an issued password: open it now.
        if(pform.getAttribute('data-must-change')==='1'){ window.top.location.href='/os'; }
      } else if(r.status===429){
        var wait=parseInt(r.headers.get('Retry-After')||'0', 10);
        setPHint('Too many attempts. Try again in '+Math.max(1, Math.ceil(wait/60))+' min.', 'err');
      } else if(r.status===401){
        window.top.location.reload();
      } else {
        var errs=d.errors||{}, first=null;
        for(var k in errs){ if(errs[k] && errs[k].length){ first=errs[k][0]; break; } }
        setPHint(first||d.error||d.message||'Could not change the password.', 'err');
      }
    }catch(err){ setPHint(err.message||'Could not change the password.', 'err'); }
    pbtn.disabled=false;
  });
}

// The site's product name (owner or admin only): POST /os/product-name; blank takes it away.
var nform=document.getElementById('product-name-form');
if(nform){
  var pname=document.getElementById('product-name'), pnhint=document.getElementById('product-name-hint'), pnbtn=document.getElementById('product-name-save');
  nform.addEventListener('submit', async function(e){
    e.preventDefault(); pnbtn.disabled=true; pnhint.className='hint';
    try{
      var r=await fetch('/os/product-name',{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-Token':csrfToken()},body:JSON.stringify({name:pname.value})});
      var d=await r.json().catch(function(){return {};});
      if(!r.ok||!d.ok){ var first=d.errors&&d.errors.name&&d.errors.name[0]; pnhint.textContent=first||d.error||'Could not save the name.'; pnhint.className='hint err'; }
      else { pname.value=d.name; pnhint.textContent=d.name?'Saved. Reload the console to see it in the title.':(d.shown?'Cleared: the install\'s name, '+d.shown+', is shown.':'Cleared: Semitexa OS is shown.'); pnhint.className='hint ok'; }
    }catch(err){ pnhint.textContent=err.message||'Could not save the name.'; pnhint.className='hint err'; }
    pnbtn.disabled=false;
  });
}

// The site's home app (owner or admin only): POST /os/home-app; '' takes it away.
var home=document.getElementById('home-app');
if(home){
  var hhint=document.getElementById('home-app-hint'), was=home.value;
  home.addEventListener('change', async function(){
    var want=home.value; home.disabled=true; hhint.className='hint';
    try{
      var r=await fetch('/os/home-app',{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-Token':csrfToken()},body:JSON.stringify({app:want})});
      var d=await r.json().catch(function(){return {};});
      if(!r.ok||!d.ok){ home.value=was; hhint.textContent=d.error||'Could not save the home app.'; hhint.className='hint err'; }
      else { was=home.value=d.app; hhint.textContent=d.app?'Saved: '+d.app+' opens on arrival.':'Saved: people land on the launcher.'; hhint.className='hint ok'; }
    }catch(err){ home.value=was; hhint.textContent=err.message||'Could not save the home app.'; hhint.className='hint err'; }
    home.disabled=false;
  });
}

// The site's look (owner or admin only): POST /os/site-skin {action:'share'|'clear'}.
var sshare=document.getElementById('site-skin-share');
if(sshare){
  var skclear=document.getElementById('site-skin-clear'), sknow=document.getElementById('site-skin-now'), skhint=document.getElementById('site-skin-hint');
  var siteSkin=async function(action){
    sshare.disabled=skclear.disabled=true; skhint.className='hint';
    try{
      var r=await fetch('/os/site-skin',{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-Token':csrfToken()},body:JSON.stringify({action:action})});
      var d=await r.json().catch(function(){return {};});
      if(!r.ok||!d.ok){ skhint.textContent=d.error||'Could not save the site look.'; skhint.className='hint err'; }
      else { sknow.textContent=d.label||'The default look'; skclear.hidden=!d.label; skhint.textContent=d.label?'Shared: everyone without a skin of their own sees it.':'Cleared: the default look is shown.'; skhint.className='hint ok'; }
    }catch(err){ skhint.textContent=err.message||'Could not save the site look.'; skhint.className='hint err'; }
    sshare.disabled=skclear.disabled=false;
  };
  sshare.addEventListener('click', function(){ siteSkin('share'); });
  skclear.addEventListener('click', function(){ siteSkin('clear'); });
}

// Registration (owner or admin only): POST /os/registration. Opening is
// refused with the reason (422 {error}) while it could not work.
var reg=document.getElementById('registration-open');
if(reg){
  var rhint=document.getElementById('registration-hint');
  reg.addEventListener('change', async function(){
    var want=reg.checked; reg.disabled=true; rhint.textContent=''; rhint.className='hint';
    try{
      var r=await fetch('/os/registration',{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-Token':csrfToken()},body:JSON.stringify({open:want})});
      var d=await r.json().catch(function(){return {};});
      // An answer with no saved state (a proxy's 503) keeps the box as it was, so the click can be retried.
      reg.checked=typeof d.open==='boolean'?d.open:!want;
      if(!r.ok||!d.ok){ rhint.textContent=d.error||'Could not change registration.'; rhint.className='hint err'; }
      else if(d.open&&d.why){ rhint.textContent='Opened, but it does not work here: '+d.why+'.'; rhint.className='hint err'; }
      else { rhint.textContent=d.open?'Open: the sign-in page links to the sign-up form.':'Closed.'; rhint.className='hint ok'; }
    }catch(err){ reg.checked=!want; rhint.textContent=err.message||'Could not change registration.'; rhint.className='hint err'; }
    reg.disabled=false;
  });
}

// Sessions (any signed-in account): POST /os/sessions/end with one listed id, or
// {others:true}. The list is rendered by the handler; a done ending reloads it.
var shint=document.getElementById('sessions-hint');
async function endSessions(body, btn){
  btn.disabled=true; if(shint){ shint.textContent=''; shint.className='hint'; }
  try{
    var r=await fetch('/os/sessions/end',{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-Token':csrfToken()},body:JSON.stringify(body)});
    var d=await r.json().catch(function(){return {};});
    if(r.status===401){ window.top.location.reload(); return; }
    if(r.ok&&d.ok){ window.location.reload(); return; }
    if(shint){ shint.textContent=d.error||'Could not end the session.'; shint.className='hint err'; }
  }catch(err){ if(shint){ shint.textContent=err.message||'Could not end the session.'; shint.className='hint err'; } }
  btn.disabled=false;
}
document.querySelectorAll('.end-session').forEach(function(btn){
  btn.addEventListener('click', function(){ endSessions({id:btn.getAttribute('data-session')}, btn); });
});
var endOthers=document.getElementById('end-others');
if(endOthers){ endOthers.addEventListener('click', function(){ endSessions({others:true}, endOthers); }); }

// Access tokens: POST /os/tokens {name} answers the token once; it is shown in
// #token-once until the page reloads, and never again. Revoke: POST /os/tokens/revoke {id}.
document.querySelectorAll('.mcp-url').forEach(function(el){ el.textContent=window.location.origin+'/mcp'; });
var tform=document.getElementById('token-form');
if(tform){
  var thint=document.getElementById('token-hint'), tname=document.getElementById('token-name'), tbtn=document.getElementById('create-token'), tdays=document.getElementById('token-days');
  tform.addEventListener('submit', async function(e){
    e.preventDefault(); tbtn.disabled=true; thint.textContent=''; thint.className='hint';
    try{
      var r=await fetch('/os/tokens',{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-Token':csrfToken()},body:JSON.stringify(tdays?{name:(tname.value||'').trim(),days:Number(tdays.value)}:{name:(tname.value||'').trim()})});
      var d=await r.json().catch(function(){return {};});
      if(r.status===401){ window.top.location.reload(); return; }
      if(r.ok&&d.ok&&d.token){
        // Each new token is added to the box, never written over an earlier one: a token not
        // yet copied would be live with its secret gone (review, os#61).
        // The name is a label of its own: the code holds the token alone, so selecting it copies only that.
        var box=document.getElementById('token-once'), label=document.createElement('span'), code=document.createElement('code');
        label.className='token-label'; label.textContent=d.name||'';
        code.textContent=d.token;
        box.appendChild(label); box.appendChild(code); box.hidden=false;
        tname.value=''; thint.textContent='Created. Copy it before you leave or reload this page.'; thint.className='hint ok';
      } else {
        var errs=d.errors||{}, first=(errs.name&&errs.name[0])||d.error||'Could not create the token.';
        thint.textContent=first; thint.className='hint err';
      }
    }catch(err){ thint.textContent=err.message||'Could not create the token.'; thint.className='hint err'; }
    tbtn.disabled=false;
  });
}
// Taking access back, by the id of its row: a token, or a connected application. A failure is
// said next to the row, for what it names still works (review, os#61).
function takesBack(list, button, attribute, url, words){
  document.querySelectorAll(list+' '+button).forEach(function(btn){
    btn.addEventListener('click', async function(){
      btn.disabled=true;
      // No answer is no verdict: it may have landed (review, os#61).
      var said=words.unknown;
      try{
        var r=await fetch(url,{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-Token':csrfToken()},body:JSON.stringify({id:btn.getAttribute(attribute)})});
        var once=document.getElementById('token-once');
        // Signed out. A new token still on the page is kept: a reload would lose its secret for good.
        if(r.status===401&&!(once&&!once.hidden)){ window.top.location.reload(); return; }
        if(r.ok){
          // Marked in place, no reload: a token created just now keeps its secret on the page.
          var tag=document.createElement('span'); tag.className='tag off'; tag.textContent=words.done;
          var old=btn.closest('li')&&btn.closest('li').querySelector('.revoke-hint'); if(old){ old.remove(); }
          btn.replaceWith(tag); return;
        }
        var d=await r.json().catch(function(){return {};});
        said=words.failed+(r.status===401?'you are signed out. Copy the new token on this page, then reload and sign in.':d.error||'it still works. Try again.');
      }catch(_){}
      var row=btn.closest('li'), hint=row&&row.querySelector('.revoke-hint');
      if(row&&!hint){ hint=document.createElement('span'); hint.className='hint err revoke-hint'; row.querySelector('.what').appendChild(hint); }
      if(hint){ hint.textContent=said; }
      btn.disabled=false;
    });
  });
}
takesBack('#tokens','.revoke-token','data-token','/os/tokens/revoke',{done:'Revoked',failed:'Not revoked: ',unknown:'Could not confirm the revoke: reload to see whether the token is still live.'});
takesBack('#connected','.end-connection','data-connection','/os/agent/end',{done:'Ended',failed:'Not ended: ',unknown:'Could not confirm it: reload to see whether the application is still connected.'});
