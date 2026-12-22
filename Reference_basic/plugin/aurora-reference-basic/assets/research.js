/* Context describes a question; authorization remains entirely on the server. */
(function () {
  'use strict';
  const relevantChoice='@relevant'; // Not a valid collection ID; never sent as one.
  const messageLimit=40;
  let citationSequence=0;
  function citationLabels(sources) {
    const multipleDocuments=new Set(sources.map(source=>source.document_id)).size>1;
    const labels=sources.map(source=>{
      const {label,kind}=source.structure||{};
      const pages=source.physical_pages||[];
      const pageLabel=pages.length?(pages.length===1?'p. ':'pp. ')+pages.join(', '):'';
      const prefix={article:'Article ',paragraph:'Paragraph ',section:'Section ',chapter:'Chapter ',part:'Part ',title:'Title '}[kind]||'';
      const location=label?prefix+label:pageLabel;
      return location?(multipleDocuments?source.title+' · ':'')+location:source.title;
    });
    return labels.map((label,i)=>labels.indexOf(label)===labels.lastIndexOf(label)?label:label+' · source '+(i+1));
  }

  // Indexed Ask and the knowledge HTTP endpoint serialize object keys differently.
  function sameCitationValue(expected, actual) {
    if(expected===actual)return true;
    if(!expected||!actual||typeof expected!=='object'||typeof actual!=='object')return false;
    if(Array.isArray(expected)||Array.isArray(actual)){
      return Array.isArray(expected)&&Array.isArray(actual)&&expected.length===actual.length&&
        expected.every((value,index)=>sameCitationValue(value,actual[index]));
    }
    const keys=Object.keys(expected);
    return keys.length===Object.keys(actual).length&&
      keys.every(key=>Object.hasOwn(actual,key)&&sameCitationValue(expected[key],actual[key]));
  }
  function markdownText(value) {
    return value.replace(/\r\n?/g,'\n').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;')
      .replace(/[\\`*_\[\]#!~|]/g,'\\$&').replace(/^([ \t]*)([-+=]+)/gm,'$1\\$2')
      .replace(/^([ \t]*\d+)([.)])(?=\s|$)/gm,'$1\\$2');
  }
  function serializeConversation(title, time, disclaimer, messages, mode) {
    const lines=['# '+markdownText(title),'','Exported '+time.toISOString(),'','Research mode · '+mode,''];
    for(const message of messages){
      lines.push('## '+markdownText(message.label),'');
      if(message.collection)lines.push('Collection · '+markdownText(message.collection),'');
      if(message.context)lines.push(markdownText(message.context),'');
      if(message.terminology?.length){
        lines.push('Matched glossary','');
        for(const [term,meaning] of message.terminology)lines.push('- '+markdownText(term+' → '+meaning));
        lines.push('');
      }
      const labels=citationLabels(message.sources);
      const labelsById=new Map(message.sources.map((source,i)=>[source.citation_id,labels[i]]));
      for(const claim of message.claims){
        lines.push(markdownText(claim.text)+' '+claim.citations.map(id=>'['+markdownText(labelsById.get(id))+']').join(' '),'');
      }
      if(message.text)lines.push(markdownText(message.text),'');
      if(message.sources.length)lines.push('### Sources','');
      for(const [i,source] of message.sources.entries()){
        const label=labels[i];
        lines.push('- **'+markdownText(label)+'** · Revision '+markdownText(source.revision_id));
      }
      if(message.sources.length)lines.push('');
    }
    lines.push('---','',markdownText(disclaimer),'');
    return lines.join('\n');
  }
  async function request(url, nonce, body, signal) {
    const headers = {Accept: 'application/json', [nonce === 'start' || nonce.startsWith('g.') ? 'X-Aurora-Guest' : 'X-WP-Nonce']: nonce};
    const options = {credentials: 'same-origin', cache: 'no-store', redirect: 'error', headers, signal};
    if (body !== undefined) { options.method = 'POST'; headers['Content-Type'] = 'application/json'; options.body = JSON.stringify(body); }
    const response = await fetch(url, options);
    if (!response.ok) {
      const error = new Error('Research request failed.');error.status=response.status;
      try {
        const data=await response.json();
        error.code=typeof data?.code==='string'?data.code:'';
        if(typeof data.message==='string')error.message=data.message;
      } catch (_) {}
      throw error;
    }
    return response.json();
  }
  function init(root) {
    const form=root.querySelector('[data-form]'), status=root.querySelector('[data-status]'), agreement=root.querySelector('[data-agreement]'), question=root.querySelector('[data-question]'), transcript=root.querySelector('[data-transcript]'), send=root.querySelector('[data-send]'), clear=root.querySelector('[data-clear]');
    const save=root.querySelector('[data-save]'),title=root.dataset.title||'Knowledge Assistant';
    const docPrevious=root.querySelector('[data-doc-previous]'), docNext=root.querySelector('[data-doc-next]');
    const docStatus=root.querySelector('[data-doc-status]');
    let documentsPage=1, loadingDocuments=false;
    async function libraryPage(page) {
      if (loadingDocuments || !root.dataset.libraryDocuments) return;
      loadingDocuments=true;
      docPrevious.disabled=true; docNext.disabled=true;
      try {
        const url=new URL(root.dataset.libraryDocuments);
        url.searchParams.set('library_page', String(page));
        const data=await request(url, root.dataset.nonce);
        if (!Array.isArray(data.documents) || !Number.isInteger(data.total) || data.page_size!==20) throw new Error('Invalid library page');
        const rows=new Map();
        for (const row of data.documents) {
          if (typeof row.title!=='string' || !/^D-[a-f0-9]{32}$/.test(row.document)) continue;
          rows.set('document:'+row.document,row.title);
        }
        agreement.replaceChildren(makeOption(relevantChoice,'All relevant documents'),...Array.from(rows, ([id,title])=>makeOption(id,title)));
        documentsPage=page;
        docPrevious.hidden=page===1;
        docNext.hidden=page*data.page_size>=data.total;
        docStatus.textContent='';
      } catch (_) { docStatus.textContent='Document choices are unavailable. You can search the library.'; }
      finally { loadingDocuments=false;docPrevious.disabled=false;docNext.disabled=false; }
    }
    docPrevious.addEventListener('click',()=>libraryPage(documentsPage-1));
    docNext.addEventListener('click',()=>libraryPage(documentsPage+1));
    function setStatus(text, shownInConversation=false) {
      status.classList.toggle('tcrc-ca-visually-hidden',shownInConversation);
      status.textContent=text;
    }
    let controller=null, busy=false, generation=0;
    const citationRequests=new Set();
    const messages=new WeakMap();
    function displayedMessages(){return Array.from(transcript.children,node=>messages.get(node)).filter(Boolean);}
    function updateSave(){save.disabled=!displayedMessages().some(message=>message.kind==='user');}
    function cancelCitations(){citationRequests.forEach(c=>c.abort());citationRequests.clear();}
    function reset() { cancelCitations();transcript.replaceChildren(); question.value='';updateSave(); }
    function unavailable(text) {
      cancel();reset();form.hidden=true;setStatus(text);
    }
    function cancel() {
      cancelCitations();generation++;if(controller)controller.abort();controller=null;busy=false;
      send.disabled=false;clear.disabled=false;
    }
    function addMessage(kind, label, text, contextText, sources=[], submitted=null, replace=null, claims=[]) {
      const collection=submitted?.agreement?Array.from(agreement.options).find(option=>option.value===submitted.agreement)?.textContent:null;
      return renderMessage({kind,label,text,collection,context:contextText,sources,submitted,claims},replace);
    }
    function renderMessage(message, replace=null) {
      const {kind,label,text,context:contextText,sources,submitted,claims}=message;
      const div=document.createElement('div'); div.className='tcrc-ca-message '+kind;
      const strong=document.createElement('strong');strong.textContent=label;
      const p=document.createElement('p');p.textContent=text;
      div.append(strong);
      const labels=citationLabels(sources),sourceViews=new Map();
      messages.set(div,message);
      sources.forEach((source,i)=>{
        const label=labels[i];
        const detail=document.createElement('details');detail.className='tcrc-ca-evidence';
        detail.id='tcrc-ca-citation-'+(++citationSequence);
        const summary=document.createElement('summary');summary.textContent=label===source.title||label.startsWith(source.title+' · ')?label:source.title+' · '+label;
        const quote=document.createElement('p');quote.className='tcrc-ca-excerpt';quote.setAttribute('aria-live','polite');
        const headings=document.createElement('p');headings.className='tcrc-ca-message-context';
        const pages=document.createElement('p');pages.className='tcrc-ca-message-context';
        const actions=document.createElement('p');
        actions.hidden=true;
        const originalLink=document.createElement('a'), downloadLink=document.createElement('a');
        actions.append(originalLink,' · ',downloadLink);
        function linkToOriginal(link,label,fragment,download,citation) {
          const url=root.dataset.original+fragment;
          link.textContent=label;
          link.href=url;
          link.target='_blank';
          link.rel='noopener noreferrer';
          link.onclick=event=>{
            event.preventDefault();
            const originalForm=document.createElement('form');
            originalForm.method='POST';originalForm.action=url;originalForm.target='_blank';
            originalForm.setAttribute('rel','noopener noreferrer');
            const fields={action:'aurora_reference_basic_original',_wpnonce:root.dataset.nonce,
              citation:JSON.stringify(citation),download:download?'1':'0'};
            for(const [name,value] of Object.entries(fields)){
              const input=document.createElement('input');
              input.type='hidden';input.name=name;input.value=value;originalForm.append(input);
            }
            document.body.append(originalForm);
            originalForm.submit();originalForm.remove();
          };
        }
        let active=null;
        detail.addEventListener('toggle',async()=>{
          if(active){active.abort();citationRequests.delete(active);active=null;}
          quote.textContent='';
          headings.textContent='';pages.textContent='';actions.hidden=true;
          if(!detail.open||!detail.isConnected||form.hidden)return;
          const current=new AbortController();active=current;citationRequests.add(current);
          quote.textContent='Verifying source…';
          try{
            const citation={citation_id:source.citation_id,snapshot:source.snapshot,document_id:source.document_id,seal:source.seal};
            const data=await request(root.dataset.citation,root.dataset.nonce,citation,current.signal);
            if(current.signal.aborted||active!==current||!detail.isConnected||!detail.open||form.hidden)return;
            const e=data&&data.evidence;
            if(!e||data.snapshot!==source.snapshot||
              !Object.keys(source).filter(k=>!['snapshot','seal'].includes(k)).every(k=>sameCitationValue(source[k],e[k])))
              throw new Error('Source revision mismatch');
            quote.textContent=e.excerpt;
            headings.textContent=(data.headings||[]).map(heading=>heading.text).join(' › ');
            const physical=e.physical_pages||[];
            if(physical.length)pages.textContent=(physical.length===1?'PDF page ':'PDF pages ')+physical.join(', ');
            const pdf=data.kind==='pdf';
            const viewLabel=pdf?(physical.length?'Open original PDF page '+physical[0]:'Open original PDF'):'Open original document';
            const fragment=pdf?(physical.length?'#page='+physical[0]:''):'#cited-passage';
            linkToOriginal(originalLink,viewLabel,fragment,false,citation);
            linkToOriginal(downloadLink,pdf?'Download original PDF':'Download original','',true,citation);
            actions.hidden=false;

          }catch(e){
            if(current.signal.aborted||active!==current||!detail.isConnected||!detail.open)return;
            if(e.status===401||e.status===403)unavailable('Access is no longer available. Open the assistant again.');
            else quote.textContent=e.status===404?'This exact source is no longer available.':'Unable to verify this source. Close and reopen to retry.';
          }finally{citationRequests.delete(current);if(active===current)active=null;}
        });
        detail.append(summary,headings,pages,quote,actions);
        sourceViews.set(source.citation_id,{label,detail,summary});
      });
      claims.forEach(claim=>{
        const line=document.createElement('p');line.textContent=claim.text;
        claim.citations.forEach(id=>{
          const {label,detail,summary}=sourceViews.get(id);
          const link=document.createElement('a');link.href='#'+detail.id;link.textContent='['+label+']';
          link.addEventListener('click',event=>{
            event.preventDefault();detail.open=true;summary.focus();
          });
          line.append(' ',link);
        });
        div.append(line);
      });
      if(text)div.append(p);
      if(contextText){const note=document.createElement('p');note.className='tcrc-ca-message-context';note.textContent=contextText;div.append(note);}
      sourceViews.forEach(({detail})=>div.append(detail));
      if(replace&&replace.isConnected)replace.replaceWith(div);else transcript.append(div);
      while(transcript.children.length>messageLimit) transcript.firstElementChild.remove();transcript.scrollTop=transcript.scrollHeight;
      updateSave();
      return div;
    }
    function makeOption(id,label) { const option=document.createElement('option');option.value=id;option.textContent=label;return option; }
    const modeNames = {fast:'Fast','evidence-first':'Evidence-first',economy:'Economy',local:'Local preview'};
    let provider = 'fictional', metered = false, statusUrl = '', researchMode = modeNames.local;
    function refusal(message, code) {
      setStatus(message);
      if (code === 'paused' && root.dataset.usage) {
        const link=document.createElement('a');
        link.href=root.dataset.usage;
        link.textContent='Open Usage';
        status.append(' ',link);
      }
    }
    async function load() {
      cancel();reset();form.hidden=true;setStatus('Checking research access…');
      const version=generation;controller=new AbortController();
      try {
        if (root.dataset.guestSession) {
          const guest=await request(root.dataset.guestSession,'start',{},controller.signal);
          if(version!==generation)return;
          if(!/^g\.[a-f0-9]{64}$/.test(guest.nonce))throw new Error('Invalid visitor session.');
          root.dataset.nonce=guest.nonce;
        }
        const data=await request(root.dataset.session,root.dataset.nonce,undefined,controller.signal);
        if(version!==generation)return;
        if(!['openai','fictional'].includes(data?.provider))throw new Error('Invalid research session.');
        provider = data.provider;
        for (const disclosure of root.querySelectorAll('[data-research-disclosure]')) {
          disclosure.hidden = provider === 'openai' ? disclosure.dataset.researchDisclosure === 'local'
            : disclosure.dataset.researchDisclosure !== 'local';
        }
        researchMode = modeNames[data.research_mode] || modeNames.local;
        if(data.paused){unavailable('Research is currently paused.');refusal('Research is currently paused.','paused');return;}
        if(!data.available){unavailable('Research is unavailable until documents are published.');return;}
        metered = data.metered === true;
        statusUrl = typeof data.status_url === 'string' ? data.status_url : '';
        libraryPage(1);
        setStatus('');
        form.hidden=false;
      } catch (e) {
        if(version!==generation)return;
        unavailable(e.status===401||e.status===403?'Research access is unavailable. Sign in with an authorized account.':'Unable to verify research settings. Refresh this page to retry.');
      } finally {if(version===generation)controller=null;}
    }
    save.addEventListener('click',()=>{
      const conversation=displayedMessages();
      if(!conversation.some(message=>message.kind==='user'))return;
      const now=new Date();
      const markdown=serializeConversation(title,now,root.querySelector('[data-disclaimer]').textContent,conversation,researchMode);
      const name=title.normalize('NFKD').replace(/[^a-z0-9]+/gi,'-').replace(/^-+|-+$/g,'').slice(0,64).toLowerCase()||'research';
      const url=URL.createObjectURL(new Blob([markdown],{type:'text/markdown;charset=utf-8'}));
      const link=document.createElement('a');link.href=url;link.download=name+'-conversation-'+now.toISOString().slice(0,19).replace(/:/g,'-')+'Z.md';
      link.hidden=true;root.append(link);link.click();link.remove();
      setTimeout(()=>URL.revokeObjectURL(url),1000);
    });
    clear.addEventListener('click',()=>{
      if(busy)return;
      cancel();reset();setStatus('');question.focus();
    });
    form.addEventListener('submit',async event=>{
      event.preventDefault();if(busy||form.hidden)return;
      const text=question.value.trim();if(!text){question.focus();return;}
      if(new TextEncoder().encode(text).length>4000){setStatus('Please shorten the question (4,000 UTF-8 bytes maximum).');return;}
      const sourceScope=agreement.value===relevantChoice?'relevant':agreement.value;
      const payload={mode:'standard',source_scope:sourceScope,question:text};
      if(provider === 'openai')payload.disclosure='openai-v1';
      try{payload.request_id=Array.from(crypto.getRandomValues(new Uint8Array(16)),v=>v.toString(16).padStart(2,'0')).join('');}
      catch(_){setStatus('Unable to prepare a request. Refresh this page.');return;}
      addMessage('user','You · '+agreement.options[agreement.selectedIndex].textContent,text,'');question.value='';
      const version=++generation;busy=true;send.disabled=true;clear.disabled=true;
      setStatus('Finding evidence and preparing your answer…',true);controller=new AbortController();
      const pending=addMessage('assistant pending',title+' · Request status',status.textContent,'');
      pending.setAttribute('aria-busy','true');
      try {
        const data=await request(root.dataset.research,root.dataset.nonce,payload,controller.signal);
        if(version!==generation)return;
        if(!data||data.schema!==1||data.provider!==provider||data.request_id!==payload.request_id||
          data.mode!=='standard'||data.source_scope!==sourceScope||
          data.usage!==(provider==='openai'?(data.direct===true?'free':'metered'):(metered?'fictional-metered':'free'))||typeof data.message!=='string'||
          !Array.isArray(data.claims)||data.claims.length>12||!Array.isArray(data.sources)||data.sources.length>32)throw new Error('Invalid response.');
        const sourceIds=new Set();
        for(const source of data.sources){
          if(!source||typeof source.citation_id!=='string'||sourceIds.has(source.citation_id)||
            typeof source.title!=='string'||typeof source.excerpt!=='string'||!Number.isInteger(source.line_start)||
            !Number.isInteger(source.line_end)||source.line_start<1||source.line_end<source.line_start||
            !/^[a-f0-9]{32}$/.test(source.snapshot)||!/^[a-f0-9]{32}$/.test(source.document_id)||
            !/^[a-f0-9]{64}$/.test(source.seal)||typeof source.revision_id!=='string')throw new Error('Invalid source.');
          sourceIds.add(source.citation_id);
        }
        if(data.status==='answer'){
          if(!data.sources.length||!data.claims.length)throw new Error('Invalid answer.');
          const cited=new Set();
          for(const claim of data.claims){
            if(!claim||typeof claim.text!=='string'||!claim.text.trim()||!Array.isArray(claim.citations)||
              !claim.citations.length||new Set(claim.citations).size!==claim.citations.length||
              !claim.citations.every(id=>sourceIds.has(id)))throw new Error('Invalid claim.');
            claim.citations.forEach(id=>cited.add(id));
          }
          if(cited.size!==sourceIds.size)throw new Error('Uncited source.');
        }else if(data.status!=='insufficient_evidence'||data.claims.length||data.sources.length){
          throw new Error('Invalid outcome.');
        }
        researchMode=modeNames[data.research_mode]||researchMode;
        addMessage('assistant',title,data.message,'',data.sources,null,pending,data.claims);
        setStatus('');
      } catch(e) {
        if(version!==generation)return;
        if(e.status===401||e.status===403){unavailable('Access is no longer available. Open the assistant again.');return;}
        question.value=text;
        const show=message=>{
          if(version!==generation)return;
          const latest=transcript.lastElementChild;
          addMessage('assistant notice',title+' · Request status',message,'',[],null,latest);
          setStatus(message,true);
        };
        const code=e.code?.replace('aurora_reference_basic_','');
        if (['paused','budget','daily','no_publication','guest_busy','guest_throttled','busy','research_question','source_unavailable'].includes(code)) {
          show(e.message);
          if (code==='paused' && root.dataset.usage) {
            const link=document.createElement('a');link.href=root.dataset.usage;link.textContent='Open Usage';
            transcript.lastElementChild.append(link);
          }
        } else if(!metered){
          show(e.status&&e.message?e.message:'Research is temporarily unavailable. Please try again.');
        }else{
          const messages={
            finishing:'Your answer was interrupted. Basic is checking the request. Please wait.',
            estimated:'No answer returned. Basic counted the maximum possible cost against the allowance. You can ask again as a new request.',
            recorded:'No answer returned. Basic recorded the usage OpenAI confirmed. You can ask again as a new request.',
            unsent:'No answer returned. Basic released the unused allowance. You can ask again.',
            unknown:'No answer returned. Check the connection and try again when Basic is available. A new request may use more of the spending allowance.'
          };
          for(let check=0;check<12 && version===generation;check++){
            let outcome='unknown';
            try {
              const data=await request(statusUrl,root.dataset.nonce,{request_id:payload.request_id},controller.signal);
              outcome=data?.outcome;
            }catch(_){}
            show(messages[outcome]||messages.unknown);
            if(outcome!=='finishing')break;
            if(check===11){
              show('Basic is still waiting for the request to finish. Wait a moment before asking again.');
              break;
            }
            await new Promise(resolve=>setTimeout(resolve,2000));
          }
        }

      } finally {if(version===generation){busy=false;send.disabled=false;clear.disabled=false;controller=null;}}
    });
    window.addEventListener('pagehide',()=>{cancel();reset();form.hidden=true;});
    window.addEventListener('pageshow',event=>{if(event.persisted)load();});
    const settings = root.querySelector('[data-ca-settings]');
    const options = root.querySelector('[data-ca-options]');
    settings?.addEventListener('click', () => {
        options.hidden = !options.hidden;
        settings.setAttribute('aria-expanded', String(!options.hidden));
        if (!options.hidden) agreement.focus();
    });
    options?.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        event.stopPropagation();
        options.hidden = true;
        settings.setAttribute('aria-expanded', 'false');
        settings.focus();
    });
    load();
  }
  document.querySelectorAll('[data-tcrc-ca], [data-ca-website-panel]').forEach(root => {
    const research = root.hasAttribute('data-tcrc-ca');
    const floating = root.closest('[data-ca-floating]');
    if (!floating) { if (research) init(root); return; }
    const launcher = floating.querySelector('[data-ca-launch]');
    const close = root.querySelector('[data-ca-minimize]');
    let initialized = false;
    function toggle(open) {
      root.hidden = !open;
      launcher.setAttribute('aria-expanded', String(open));
      if (open && research && !initialized) { init(root); initialized = true; }
      (open ? close : launcher).focus();
    }
    launcher.addEventListener('click', () => toggle(root.hidden));
    close.addEventListener('click', () => toggle(false));
    root.addEventListener('keydown', event => {
      if (event.key !== 'Escape' || event.defaultPrevented || root.querySelector('dialog[open]')) return;
      if (root.querySelector('[data-setting-help][aria-expanded="true"]')) return;
      toggle(false);
    });
    floating.hidden = false;
  });
})();
