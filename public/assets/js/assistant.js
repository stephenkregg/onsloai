// ONSLO Assistant: attachments (+), camera, talk-to-type, sending with a progress line,
// copy buttons, documents, and sharing (download, email, Facebook, X, Instagram, TikTok).
(() => {
  'use strict';

  const root = document.querySelector('[data-assistant]');
  const toastBox = document.querySelector('[data-assistant-toast]');
  let toastTimer = null;
  const toast = (text) => {
    if (!toastBox) { return; }
    toastBox.textContent = text;
    toastBox.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => { toastBox.hidden = true; }, 3500);
  };
  const copyText = async (text) => {
    try {
      await navigator.clipboard.writeText(text);
      return true;
    } catch (error) {
      const area = document.createElement('textarea');
      area.value = text;
      area.setAttribute('readonly', '');
      area.className = 'sr-only';
      document.body.appendChild(area);
      area.select();
      const ok = document.execCommand('copy');
      area.remove();
      return ok;
    }
  };
  const flash = (button, text) => {
    const label = button.querySelector('span') || button;
    const before = label.textContent;
    label.textContent = text;
    setTimeout(() => { label.textContent = before; }, 1600);
  };

  // ---- answer tools (also on the public shared page) ----------------------------------
  document.addEventListener('click', async (event) => {
    const copyTarget = event.target.closest('[data-copy-target]');
    if (copyTarget) {
      const card = copyTarget.closest('.ai-card');
      const source = card && card.querySelector('[data-copy-source]');
      if (source && await copyText(source.textContent.trim())) { flash(copyTarget, 'Copied'); }
      return;
    }
    const copyCode = event.target.closest('[data-copy-code]');
    if (copyCode) {
      const code = copyCode.parentElement.querySelector('code');
      if (code && await copyText(code.textContent)) { flash(copyCode, 'Copied'); }
      return;
    }
    const copyAnswer = event.target.closest('[data-copy-answer]');
    if (copyAnswer) {
      const answer = copyAnswer.closest('.assistant-message').querySelector('[data-answer]');
      if (answer && await copyText(answer.innerText.trim())) { flash(copyAnswer, 'Copied'); }
      return;
    }
    const toggle = event.target.closest('[data-document-toggle]');
    if (toggle) {
      const documentCard = toggle.closest('[data-document]');
      const open = documentCard.classList.toggle('is-open');
      toggle.textContent = open ? 'Show less' : 'Show all';
    }
  });
  document.querySelectorAll('[data-document]').forEach((card) => markLongDocuments(card));
  function markLongDocuments(card) {
    const body = card.querySelector('.ai-document-body');
    const button = card.querySelector('[data-document-toggle]');
    if (body && button) { button.hidden = body.scrollHeight <= 420; }
  }

  if (!root) { return; }

  const form = root.querySelector('[data-assistant-form]');
  const input = root.querySelector('[data-assistant-input]');
  const messages = root.querySelector('[data-assistant-messages]');
  const welcome = root.querySelector('[data-assistant-welcome]');
  const thinking = root.querySelector('[data-assistant-thinking]');
  const thinkingText = root.querySelector('[data-thinking-text]');
  const errorBox = root.querySelector('[data-assistant-error]');
  const list = root.querySelector('[data-attachment-list]');
  const carrier = root.querySelector('[data-file-carrier]');
  const plusToggle = root.querySelector('[data-plus-toggle]');
  const plusMenu = root.querySelector('[data-plus-menu]');
  const conversationField = root.querySelector('[data-conversation-id]');
  const sendButton = root.querySelector('[data-send]');
  const csrf = form.querySelector('input[name="_token"]').value;
  const MAX_FILES = 4;
  let files = [];
  let busy = false;

  // ---- composer -------------------------------------------------------------------------
  const grow = () => {
    input.style.height = 'auto';
    input.style.height = Math.min(input.scrollHeight, 240) + 'px';
  };
  input.addEventListener('input', grow);
  const touch = window.matchMedia('(pointer: coarse)').matches;
  input.addEventListener('keydown', (event) => {
    if (event.key === 'Enter' && !event.shiftKey && !touch && !event.isComposing) {
      event.preventDefault();
      form.requestSubmit();
    }
  });
  if (touch) { root.querySelector('[data-composer-hint]').textContent = ''; }
  root.querySelectorAll('[data-suggest]').forEach((button) => button.addEventListener('click', () => {
    input.value = button.dataset.suggest;
    grow();
    input.focus();
    input.setSelectionRange(input.value.length, input.value.length);
    if (/document/i.test(button.dataset.suggest)) { pick('document'); }
  }));

  // ---- + menu and attachments -----------------------------------------------------------
  const closePlus = () => { plusMenu.hidden = true; plusToggle.setAttribute('aria-expanded', 'false'); };
  plusToggle.addEventListener('click', () => {
    plusMenu.hidden = !plusMenu.hidden;
    plusToggle.setAttribute('aria-expanded', String(!plusMenu.hidden));
  });
  document.addEventListener('click', (event) => {
    if (!event.target.closest('.ai-plus')) { closePlus(); }
    if (!event.target.closest('.ai-share')) { closeShareMenus(); }
  });
  plusMenu.querySelectorAll('[data-pick]').forEach((button) => button.addEventListener('click', () => {
    closePlus();
    pick(button.dataset.pick);
  }));
  function pick(kind) {
    if (kind === 'camera' && !touch && navigator.mediaDevices && navigator.mediaDevices.getUserMedia) {
      openCamera();
      return;
    }
    root.querySelector('[data-file-input="' + kind + '"]').click();
  }
  root.querySelectorAll('[data-file-input]').forEach((picker) => picker.addEventListener('change', () => {
    addFiles(Array.from(picker.files));
    picker.value = '';
  }));
  const formatSize = (bytes) => bytes >= 1048576 ? (bytes / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(bytes / 1024)) + ' KB';
  const kindOf = (file) => file.type.startsWith('image/') ? 'image' : (file.type.startsWith('video/') ? 'video' : 'document');
  function addFiles(newFiles) {
    for (const file of newFiles) {
      if (files.length >= MAX_FILES) {
        toast('You can attach up to ' + MAX_FILES + ' files at a time.');
        break;
      }
      files.push(file);
    }
    renderFiles();
  }
  function renderFiles() {
    list.textContent = '';
    files.forEach((file, index) => {
      const chip = document.createElement('span');
      chip.className = 'ai-file-chip ai-file-' + kindOf(file);
      const name = document.createElement('span');
      name.className = 'ai-file-name';
      name.textContent = file.name;
      const size = document.createElement('small');
      size.textContent = formatSize(file.size);
      const remove = document.createElement('button');
      remove.type = 'button';
      remove.className = 'ai-file-remove';
      remove.setAttribute('aria-label', 'Remove ' + file.name);
      remove.textContent = '×';
      remove.addEventListener('click', () => { files.splice(index, 1); renderFiles(); });
      chip.append(kindIcon(kindOf(file)), name, size, remove);
      list.appendChild(chip);
    });
    list.hidden = files.length === 0;
  }
  function kindIcon(kind) {
    const icon = document.createElement('span');
    icon.className = 'ai-file-kind';
    icon.textContent = kind === 'image' ? '🖼' : (kind === 'video' ? '🎬' : '📄');
    icon.setAttribute('aria-hidden', 'true');
    return icon;
  }
  // Drop files or paste images straight into the composer.
  form.addEventListener('dragover', (event) => { event.preventDefault(); form.classList.add('is-dragging'); });
  form.addEventListener('dragleave', () => form.classList.remove('is-dragging'));
  form.addEventListener('drop', (event) => {
    event.preventDefault();
    form.classList.remove('is-dragging');
    addFiles(Array.from(event.dataTransfer.files));
  });
  input.addEventListener('paste', (event) => {
    const pasted = Array.from(event.clipboardData.files || []);
    if (pasted.length) {
      event.preventDefault();
      addFiles(pasted);
    }
  });

  // ---- camera (computers; phones use their own camera app) -------------------------------
  const cameraDialog = document.querySelector('[data-camera-dialog]');
  const cameraVideo = cameraDialog.querySelector('[data-camera-video]');
  let cameraStream = null;
  async function openCamera() {
    try {
      cameraStream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' }, audio: false });
      cameraVideo.srcObject = cameraStream;
      cameraDialog.showModal();
    } catch (error) {
      root.querySelector('[data-file-input="camera"]').click();
    }
  }
  const stopCamera = () => {
    if (cameraStream) { cameraStream.getTracks().forEach((track) => track.stop()); }
    cameraStream = null;
    if (cameraDialog.open) { cameraDialog.close(); }
  };
  cameraDialog.querySelector('[data-camera-cancel]').addEventListener('click', stopCamera);
  cameraDialog.addEventListener('close', stopCamera);
  cameraDialog.querySelector('[data-camera-shoot]').addEventListener('click', () => {
    const canvas = cameraDialog.querySelector('[data-camera-canvas]');
    canvas.width = cameraVideo.videoWidth || 1280;
    canvas.height = cameraVideo.videoHeight || 720;
    canvas.getContext('2d').drawImage(cameraVideo, 0, 0, canvas.width, canvas.height);
    canvas.toBlob((blob) => {
      if (blob) {
        const stamp = new Date().toISOString().slice(0, 19).replace(/[:T]/g, '-');
        addFiles([new File([blob], 'camera-' + stamp + '.jpg', { type: 'image/jpeg' })]);
      }
      stopCamera();
    }, 'image/jpeg', 0.9);
  });

  // ---- talk to type -------------------------------------------------------------------------
  const micButton = root.querySelector('[data-mic]');
  const Recognition = window.SpeechRecognition || window.webkitSpeechRecognition;
  let recognizer = null;
  let baseText = '';
  micButton.addEventListener('click', () => {
    if (!Recognition) {
      toast('Talk to type works in Chrome, Edge and Safari. Your phone keyboard\'s mic also works here.');
      return;
    }
    if (recognizer) {
      recognizer.stop();
      return;
    }
    recognizer = new Recognition();
    recognizer.lang = document.documentElement.lang || navigator.language || 'en-US';
    recognizer.interimResults = true;
    recognizer.continuous = true;
    baseText = input.value ? input.value.replace(/\s*$/, ' ') : '';
    recognizer.onresult = (event) => {
      let heard = '';
      for (let i = 0; i < event.results.length; i++) { heard += event.results[i][0].transcript; }
      input.value = baseText + heard;
      grow();
    };
    recognizer.onerror = (event) => {
      if (event.error === 'not-allowed' || event.error === 'service-not-allowed') {
        toast('Allow the microphone for this site to talk to type.');
      }
    };
    recognizer.onend = () => {
      recognizer = null;
      micButton.classList.remove('is-listening');
      micButton.setAttribute('aria-pressed', 'false');
      input.focus();
    };
    recognizer.start();
    micButton.classList.add('is-listening');
    micButton.setAttribute('aria-pressed', 'true');
  });

  // ---- sending with a progress line -------------------------------------------------------
  let thinkingTimer = null;
  const builderToggle = root.querySelector('[data-builder-toggle]');
  if (builderToggle) {
    try { builderToggle.checked = window.sessionStorage.getItem('onslo-builder') === '1'; } catch (error) { /* private mode */ }
    const applyBuilder = () => {
      form.classList.toggle('is-builder', builderToggle.checked);
      input.placeholder = builderToggle.checked ? 'Describe the change to make to the website…' : 'Message Assistant…';
      try { window.sessionStorage.setItem('onslo-builder', builderToggle.checked ? '1' : '0'); } catch (error) { /* private mode */ }
    };
    builderToggle.addEventListener('change', applyBuilder);
    applyBuilder();
  }
  function startThinking(prompt, sentFiles) {
    const topic = prompt.trim().replace(/\s+/g, ' ');
    const short = topic.length > 48 ? topic.slice(0, 48) + '…' : topic;
    const steps = [];
    if (builderToggle && builderToggle.checked) {
      steps.push('Looking through the website code…', 'Reading the files involved…', 'Planning the change…', 'Drafting the changes…', 'Checking the edits…', 'Still working: big changes can take a few minutes…');
    }
    sentFiles.forEach((file) => {
      const kind = kindOf(file);
      steps.push(kind === 'image' ? 'Looking at ' + file.name + '…' : (kind === 'video' ? 'Checking the video ' + file.name + '…' : 'Reading ' + file.name + '…'));
    });
    if (steps.length) {
      // Website builder steps are already set.
    } else if (/\b(picture|image|draw|illustrat|logo|poster)\b/i.test(topic)) {
      steps.push('Planning the picture…', 'Creating the picture… this can take a moment');
    } else if (/\b(email|letter|post|caption|message|tweet)\b/i.test(topic)) {
      steps.push('Understanding what you need…', 'Drafting your text…', 'Polishing the wording…');
    } else if (/\b(report|essay|document|plan|article|resume|summar)/i.test(topic)) {
      steps.push('Reading your request…', 'Outlining the document…', 'Writing it up…');
    } else if (/\b(calendar|meeting|appointment|schedule|remind|tomorrow|next week)\b/i.test(topic)) {
      steps.push('Checking your calendar…', 'Working out the dates…', 'Getting it ready…');
    } else if (/\b(message|messenger|tell|reply|send)\b/i.test(topic)) {
      steps.push('Looking through your messages…', 'Preparing the message…', 'Almost ready…');
    } else if (/\b(latest|news|today|current|price|research|compare|find|search|who is|best)\b/i.test(topic)) {
      steps.push('Searching the web…', 'Reading sources…', 'Comparing what I found…', 'Writing the answer with sources…');
    } else {
      steps.push(short ? 'Thinking about “' + short + '”…' : 'Thinking…', 'Putting the answer together…', 'Almost there…');
    }
    let index = 0;
    thinkingText.textContent = steps[0];
    thinking.hidden = false;
    thinkingTimer = setInterval(() => {
      index = Math.min(index + 1, steps.length - 1);
      thinkingText.textContent = steps[index];
    }, builderToggle && builderToggle.checked ? 9000 : 2600);
    thinking.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
  }
  function stopThinking() {
    clearInterval(thinkingTimer);
    thinking.hidden = true;
  }
  function showPending(prompt, sentFiles) {
    const article = document.createElement('article');
    article.className = 'assistant-message from-user is-pending';
    if (sentFiles.length) {
      const attached = document.createElement('div');
      attached.className = 'ai-attached';
      sentFiles.forEach((file) => {
        const chip = document.createElement('span');
        chip.className = 'ai-file-chip';
        chip.append(kindIcon(kindOf(file)), document.createTextNode(' ' + file.name));
        attached.appendChild(chip);
      });
      article.appendChild(attached);
    }
    const paragraph = document.createElement('p');
    paragraph.textContent = prompt;
    article.appendChild(paragraph);
    messages.appendChild(article);
    if (welcome) { welcome.hidden = true; }
  }

  // Shows a new answer a little at a time, like it is being written.
  function typeOut(article) {
    const answer = article.querySelector('[data-answer]');
    if (!answer || window.matchMedia('(prefers-reduced-motion: reduce)').matches) { return Promise.resolve(); }
    const tools = article.querySelector('.ai-answer-tools');
    const walker = document.createTreeWalker(answer, NodeFilter.SHOW_TEXT | NodeFilter.SHOW_ELEMENT);
    const steps = [];
    let total = 0;
    while (walker.nextNode()) {
      const node = walker.currentNode;
      if (node.nodeType === Node.TEXT_NODE) {
        if (node.textContent.length && !(node.parentElement && node.parentElement.closest('[hidden]'))) {
          steps.push({ node, text: node.textContent });
          total += node.textContent.length;
          node.textContent = '';
        }
      } else if (node.matches('img, video, button, input, .ai-action-bar, .ai-diff, figcaption a')) {
        steps.push({ node, element: true });
        node.classList.add('ai-typing-hidden');
      }
    }
    article.classList.add('is-typing');
    if (tools) { tools.classList.add('ai-typing-hidden'); }
    // About 6 seconds at most however long the answer is, and never slower than ~120 characters a second.
    const perFrame = Math.max(2, Math.ceil(total / 360));
    return new Promise((resolve) => {
      let index = 0;
      let offset = 0;
      const frame = () => {
        let budget = perFrame;
        while (budget > 0 && index < steps.length) {
          const step = steps[index];
          if (step.element) {
            step.node.classList.remove('ai-typing-hidden');
            index++;
            continue;
          }
          const take = Math.min(budget, step.text.length - offset);
          offset += take;
          budget -= take;
          step.node.textContent = step.text.slice(0, offset);
          if (offset >= step.text.length) {
            index++;
            offset = 0;
          }
        }
        if (index < steps.length) {
          window.requestAnimationFrame(frame);
        } else {
          article.classList.remove('is-typing');
          if (tools) { tools.classList.remove('ai-typing-hidden'); }
          resolve();
        }
      };
      window.requestAnimationFrame(frame);
    });
  }

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (busy) { return; }
    const prompt = input.value.trim();
    if (prompt === '' && files.length === 0) {
      input.focus();
      return;
    }
    if (recognizer) { recognizer.stop(); }
    busy = true;
    sendButton.disabled = true;
    errorBox.hidden = true;
    const sentFiles = files.slice();
    const data = new FormData(form);
    data.delete('attachments[]');
    sentFiles.forEach((file) => data.append('attachments[]', file, file.name));
    showPending(prompt, sentFiles);
    startThinking(prompt, sentFiles);
    input.value = '';
    grow();
    files = [];
    renderFiles();
    try {
      // Always show the thinking animation and its summary for at least 3 seconds.
      const minimumWait = new Promise((resolve) => setTimeout(resolve, 3000));
      const response = await fetch(form.action, { method: 'POST', body: data, headers: { Accept: 'application/json' }, credentials: 'same-origin' });
      const result = await response.json().catch(() => ({ ok: false, error: 'The Assistant could not answer right now. Please try again.' }));
      await minimumWait;
      if (!result.ok) { throw new Error(result.error || 'The Assistant could not answer right now.'); }
      stopThinking();
      messages.innerHTML = result.html;
      messages.querySelectorAll('[data-document]').forEach((card) => markLongDocuments(card));
      conversationField.value = String(result.conversationId);
      if (window.history && window.history.replaceState) { window.history.replaceState({}, '', result.url); }
      const answers = messages.querySelectorAll('.from-assistant');
      if (answers.length) {
        const newest = answers[answers.length - 1];
        newest.scrollIntoView({ block: 'start', behavior: 'smooth' });
        await typeOut(newest);
      }
    } catch (error) {
      const pending = messages.querySelector('.is-pending');
      if (pending) { pending.remove(); }
      input.value = prompt;
      grow();
      files = sentFiles;
      renderFiles();
      errorBox.textContent = error.message;
      errorBox.hidden = false;
      if (!messages.children.length && welcome) { welcome.hidden = false; }
    } finally {
      stopThinking();
      busy = false;
      sendButton.disabled = false;
    }
  });

  // ---- sharing --------------------------------------------------------------------------
  function closeShareMenus() {
    root.querySelectorAll('[data-share-menu]').forEach((menu) => {
      menu.hidden = true;
      const button = menu.parentElement.querySelector('[data-share-toggle]');
      if (button) { button.setAttribute('aria-expanded', 'false'); }
    });
  }
  const links = {};
  async function shareLink(messageId) {
    if (links[messageId]) { return links[messageId]; }
    const body = new FormData();
    body.append('_token', csrf);
    body.append('message_id', messageId);
    const response = await fetch('/assistant/share', { method: 'POST', body, headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    const result = await response.json();
    if (!result.ok) { throw new Error(result.error || 'The share link could not be made.'); }
    links[messageId] = result;
    return result;
  }
  async function imageFile(article) {
    const image = article.querySelector('.ai-image img');
    if (!image) { return null; }
    const response = await fetch(image.src, { credentials: 'same-origin' });
    const blob = await response.blob();
    return new File([blob], 'onslo-picture.png', { type: blob.type || 'image/png' });
  }
  root.addEventListener('click', async (event) => {
    const toggle = event.target.closest('[data-share-toggle]');
    if (toggle) {
      const menu = toggle.parentElement.querySelector('[data-share-menu]');
      const willOpen = menu.hidden;
      closeShareMenus();
      menu.hidden = !willOpen;
      toggle.setAttribute('aria-expanded', String(willOpen));
      const native = menu.querySelector('[data-share-native]');
      if (native) { native.hidden = !navigator.share; }
      return;
    }
    const action = event.target.closest('[data-share]');
    if (!action) { return; }
    const article = action.closest('.assistant-message');
    const messageId = article.querySelector('[data-answer]').dataset.messageId;
    const kind = action.dataset.share;
    closeShareMenus();
    try {
      if (kind === 'download') {
        const picture = article.querySelector('.ai-image a[download]');
        window.location.href = picture ? picture.href : '/assistant/download?message=' + encodeURIComponent(messageId) + '&format=txt';
        return;
      }
      if (kind === 'stop') {
        const body = new FormData();
        body.append('_token', csrf);
        body.append('message_id', messageId);
        await fetch('/assistant/unshare', { method: 'POST', body, credentials: 'same-origin' });
        delete links[messageId];
        toast('The share link for this answer no longer works.');
        return;
      }
      const shared = await shareLink(messageId);
      const url = shared.url;
      const text = shared.text;
      if (kind === 'email') {
        window.location.href = 'mailto:?subject=' + encodeURIComponent('Shared from ONSLO') + '&body=' + encodeURIComponent(text + '\n\n' + url);
      } else if (kind === 'copy-link') {
        if (await copyText(url)) { toast('Link copied. Anyone with the link can read this answer.'); }
      } else if (kind === 'facebook') {
        window.open('https://www.facebook.com/sharer/sharer.php?u=' + encodeURIComponent(url), '_blank', 'noopener,width=640,height=560');
      } else if (kind === 'x') {
        window.open('https://x.com/intent/post?text=' + encodeURIComponent(text.slice(0, 200)) + '&url=' + encodeURIComponent(url), '_blank', 'noopener,width=640,height=560');
      } else if (kind === 'instagram' || kind === 'tiktok') {
        // Instagram and TikTok have no web share link: use the phone's share sheet (pick the app there),
        // or copy the link and open the site.
        const picture = await imageFile(article).catch(() => null);
        if (picture && navigator.canShare && navigator.canShare({ files: [picture] })) {
          await navigator.share({ files: [picture], text });
        } else if (navigator.share && touch) {
          await navigator.share({ title: 'Shared from ONSLO', text, url });
        } else {
          await copyText(url);
          toast((kind === 'instagram' ? 'Instagram' : 'TikTok') + ' opened in a new tab. The link is copied: paste it into your post or bio.');
          window.open(kind === 'instagram' ? 'https://www.instagram.com/' : 'https://www.tiktok.com/upload', '_blank', 'noopener');
        }
      } else if (kind === 'more' && navigator.share) {
        await navigator.share({ title: 'Shared from ONSLO', text, url });
      }
    } catch (error) {
      if (error && error.name !== 'AbortError') { toast(error.message || 'Sharing did not work. Please try again.'); }
    }
  });

  // ---- action cards (Send / Confirm / Cancel) --------------------------------------------
  root.addEventListener('click', async (event) => {
    const decision = event.target.closest('[data-action-decision]');
    if (!decision) { return; }
    const card = decision.closest('[data-action-card]');
    card.querySelectorAll('button').forEach((button) => { button.disabled = true; });
    const body = new FormData();
    body.append('_token', csrf);
    body.append('action_id', card.dataset.actionId);
    body.append('decision', decision.dataset.actionDecision);
    try {
      const response = await fetch('/assistant/action', { method: 'POST', body, headers: { Accept: 'application/json' }, credentials: 'same-origin' });
      const result = await response.json();
      if (result.html) { card.outerHTML = result.html; }
      toast(result.ok ? (decision.dataset.actionDecision === 'confirm' ? 'Done.' : 'Cancelled. Nothing was changed.') : (result.error || 'That did not work.'));
    } catch (error) {
      card.querySelectorAll('button').forEach((button) => { button.disabled = false; });
      toast('Could not reach ONSLO. Check your connection and try again.');
    }
  });

  // ---- thumbs up / down ------------------------------------------------------------------
  root.addEventListener('click', async (event) => {
    const thumb = event.target.closest('[data-feedback]');
    if (!thumb) { return; }
    const tools = thumb.closest('.ai-answer-tools');
    const messageId = thumb.closest('.assistant-message').querySelector('[data-answer]').dataset.messageId;
    const rating = thumb.classList.contains('is-on') ? 'none' : thumb.dataset.feedback;
    tools.querySelectorAll('[data-feedback]').forEach((button) => {
      const on = button.dataset.feedback === rating;
      button.classList.toggle('is-on', on);
      button.setAttribute('aria-pressed', String(on));
    });
    const body = new FormData();
    body.append('_token', csrf);
    body.append('message_id', messageId);
    body.append('rating', rating);
    fetch('/assistant/feedback', { method: 'POST', body, credentials: 'same-origin' }).catch(() => {});
    if (rating !== 'none') { toast('Thanks for the feedback.'); }
  });

  // ---- read aloud ------------------------------------------------------------------------
  let speakingButton = null;
  root.addEventListener('click', (event) => {
    const listen = event.target.closest('[data-read-aloud]');
    if (!listen) { return; }
    if (!('speechSynthesis' in window)) {
      toast('Reading aloud is not available in this browser.');
      return;
    }
    const stopping = speakingButton === listen;
    window.speechSynthesis.cancel();
    if (speakingButton) {
      speakingButton.classList.remove('is-on');
      speakingButton.setAttribute('aria-pressed', 'false');
      speakingButton = null;
    }
    if (stopping) { return; }
    const answer = listen.closest('.assistant-message').querySelector('[data-answer]');
    const clone = answer.cloneNode(true);
    clone.querySelectorAll('.ai-code, [data-action-card] .ai-action-bar, button').forEach((node) => node.remove());
    const utterance = new SpeechSynthesisUtterance(clone.innerText.replace(/\s+/g, ' ').trim().slice(0, 32000));
    utterance.lang = document.documentElement.lang || navigator.language || 'en-US';
    utterance.onend = () => {
      listen.classList.remove('is-on');
      listen.setAttribute('aria-pressed', 'false');
      speakingButton = null;
    };
    speakingButton = listen;
    listen.classList.add('is-on');
    listen.setAttribute('aria-pressed', 'true');
    window.speechSynthesis.speak(utterance);
  });

  grow();
  const last = messages.lastElementChild;
  if (last) { last.scrollIntoView({ block: 'start' }); }
})();
