// The look of a page inside a window of the OS: the shell's light or dark mode, the site's theme
// and the person's skin. A page in the shell's frame takes all three from the shell itself, before
// its first paint and as they change. Anywhere else (a native window) there is no shell to ask: the
// mode is the person's preference, resolved as the shell does ('auto': prefers-color-scheme, else
// dark 19:00-07:00), and the colours are the OS's own.
(function(){
  var root=document.documentElement;
  var owner=(document.currentScript&&document.currentScript.getAttribute('data-account'))||null; // whose page this is
  function applyMode(eff){
    if(root.getAttribute('data-skin-mode')===eff) return;
    root.setAttribute('data-skin-mode',eff); root.setAttribute('data-mode',eff); root.style.colorScheme=eff;
  }
  var shell=null;
  try{ var up=window.parent; if(up!==window&&up.document.getElementById('os-boot')) shell=up.document; }catch(e){}
  if(shell){
    var follow=function(){
      applyMode(shell.documentElement.getAttribute('data-skin-mode')==='light'?'light':'dark');
      ['os-theme','os-skin'].forEach(function(id){ // in the shell's own order: a skin wins over a theme
        var from=shell.getElementById(id), css=from?from.textContent:'', to=document.getElementById(id);
        if(!to){ if(!css) return; to=document.createElement('style'); to.id=id; document.head.appendChild(to); }
        if(to.textContent!==css) to.textContent=css;
      });
    };
    follow();
    var seen=new MutationObserver(follow);
    seen.observe(shell.documentElement,{attributes:true,attributeFilter:['data-skin-mode']});
    seen.observe(shell.head,{childList:true,subtree:true,characterData:true});
    window.addEventListener('pagehide',function(){ seen.disconnect(); });
    window.addEventListener('pageshow',function(e){ if(e.persisted) location.reload(); });
    return;
  }
  function resolve(mode){
    if(mode==='light'||mode==='dark') return mode;
    try{ if(window.matchMedia&&window.matchMedia('(prefers-color-scheme: dark)').matches) return 'dark'; }catch(e){}
    var h=new Date().getHours(); return (h>=19||h<7)?'dark':'light';
  }
  // Null when somebody else answers for the site: a proxy with a page to sign in, here or at an address of its own.
  // By the name of the error: WebKit throws a DOMException there.
  function preferences(){
    var patience=AbortSignal.timeout?AbortSignal.timeout(30000):undefined; // not every browser has it, and all below hangs on this
    return fetch('/os/preferences',{headers:{'Accept':'application/json'},cache:'no-store',redirect:'manual',signal:patience}).then(function(r){
      if(r.status>=500) throw new Error(r.status); // a server that is down says nothing of anybody
      return r.json().catch(function(e){ if(e.name==='SyntaxError') return null; throw e; });
    });
  }
  function syncMode(){
    preferences().then(function(d){ if(d) applyMode(resolve(d.theme_mode||'auto')); }).catch(function(){});
  }
  syncMode(); window.addEventListener('focus', syncMode); setInterval(syncMode, 15000);
  // Some browsers keep the whole page alive behind another one, whatever it says of its cache, and somebody else may be
  // signed in when it is shown again. It goes away hidden, and is seen when the server has said it is the same person's.
  var asked=0, known=0; // the question asked last, and the last one that needs no answer any more
  var again=0, loading=0;
  // Still hidden then: there was no answer yet, the load takes its time, or somebody stays for text not saved.
  function askAgain(){ clearTimeout(again); again=setTimeout(whoseIsIt,8000); }
  function whoseIsIt(){
    var question=++asked;
    askAgain();
    preferences().then(function(d){
      if(question<=known) return;
      known=question; // and not only the last one asked: a slow server would never have answered that
      if(owner!==null&&d&&d.account===owner){ clearTimeout(again); root.style.visibility=''; return; }
      root.style.visibility='hidden'; askAgain(); // an earlier answer may have shown it
      loadAgain();
    },function(){}); // asked again: a server that is down has no page to show either
  }
  // As the shell does: another load would break off the one that is on its way. Asked for by its address, not reloaded:
  // a page that was the answer to a form would send that form once more, as the one who is signed in now.
  function loadAgain(){
    if(loading) return;
    loading=setTimeout(function(){ loading=0; },60000);
    location.replace(location.pathname+location.search);
  }
  window.addEventListener('pagehide',function(e){
    if(!e.persisted) return;
    root.style.visibility='hidden';
    known=asked; clearTimeout(again); // an answer that comes while it goes would show it to whoever comes next
  });
  window.addEventListener('pageshow',function(e){
    if(!e.persisted) return;
    clearTimeout(loading); loading=0; // a load it had begun ended when the page was left
    whoseIsIt();
  });
})();
