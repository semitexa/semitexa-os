// What the script of a window says, in the console's language: its page keeps every text of it in
// #app-words (OsAppHead::words()). say('saved') is one of them, say('exit', {code: 0}) one with a value.
// It is plain text: a script that puts it into markup escapes it, as a site words its texts itself.
var say=(function(){
  var words=JSON.parse(document.getElementById('app-words').textContent);
  return function(key, values){ return words[key].replace(/\{\{([a-z]+)\}\}/g, function(as, name){ return values&&name in values?values[name]:as; }); };
})();
// Why the server did not do it. Our own handlers answer in words. The framework answers (a limit, something failed
// inside) with a code in `error` and an English `message` beside it: then the window says `own`, what it knows itself.
function whyNot(status, answer, own){
  if(status===401) return say('signed-out');
  if(answer.error&&answer.message===undefined) return answer.error;
  return status===429?say('asked-too-often'):own;
}
