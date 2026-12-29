// The look of a page inside a window of the OS: the shell's light or dark mode, the site's theme
// and the person's skin. A page in the shell's frame takes all three from the shell itself, before
// its first paint and as they change. Anywhere else (a native window) there is no shell to ask: the
// mode is the person's preference, resolved as the shell does ('auto': prefers-color-scheme, else
// dark 19:00-07:00), and the colours are the OS's own.
(function(){
  var root=document.documentElement;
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
  function preferences(){
    return fetch('/os/preferences',{headers:{'Accept':'application/json'}}).then(function(r){return r.json();});
  }
  var owner=null; // whose page this is
  function syncMode(){
    preferences().then(function(d){ if(owner===null) owner=(d&&d.account)||null; applyMode(resolve((d&&d.theme_mode)||'auto')); })
      .catch(function(){});
  }
  syncMode(); window.addEventListener('focus', syncMode); setInterval(syncMode, 15000);
  // Some browsers keep the whole page alive behind another one, whatever it says of its cache, and somebody else may be
  // signed in when it is shown again. It goes away hidden, and is seen when the server has said it is the same person's.
  function whoseIsIt(){
    preferences().then(function(d){ if(owner===null||d.account!==owner) throw new Error('not theirs'); root.style.visibility=''; })
      .catch(function(){ location.reload(); setTimeout(whoseIsIt,5000); }); // still here when somebody stays for text not saved
  }
  window.addEventListener('pagehide',function(e){ if(e.persisted) root.style.visibility='hidden'; });
  window.addEventListener('pageshow',function(e){ if(e.persisted) whoseIsIt(); });
})();
