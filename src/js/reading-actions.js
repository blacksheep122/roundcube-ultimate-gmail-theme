// Reading pane, Gmail style: Reply / Reply all / Forward buttons under the message
// (message.html) and attachments as compact rows with a download button.
//
// In the preview pane the message is a framed page; core's own toolbar for it lives in the parent
// window, where the list selection is. The buttons therefore run the command in the parent when
// there is one (compose then opens the way the user's settings say: floating window, same tab on
// phones); a full-page message (action=show, extwin) runs it itself.
const label = (n, fallback) => {
  const s = window.rcmail?.get_label?.(n);
  return s && s !== n ? s : fallback;
};

function commandTarget(rc) {
  try {
    if (rc.env.framed && window.parent !== window && window.parent.rcmail?.message_list) {
      return window.parent.rcmail;
    }
  } catch {
    /* parent on another origin: never for Roundcube's own frames */
  }
  return rc;
}

function decorateAttachments(rc) {
  const list = document.getElementById('attachment-list');
  if (!list) return;
  for (const li of list.querySelectorAll(':scope > li')) {
    if (li.dataset.gmAttachment) continue;
    li.dataset.gmAttachment = '1';
    const part = (li.id || '').replace(/^attach/, '');
    // (the skin boots before rcmail.init() enables commands; core checks the command on click)
    if (!part) continue;
    const dl = document.createElement('button');
    dl.type = 'button';
    dl.className = 'gm-btn gm-btn-tonal gm-att-download';
    const name = li.querySelector('.attachment-name')?.textContent || '';
    dl.title = label('download', 'Download');
    dl.setAttribute('aria-label', `${dl.title} ${name}`.trim());
    dl.innerHTML = '<i class="ico ico-download" aria-hidden="true"></i>';
    const text = document.createElement('span');
    text.textContent = dl.title;
    dl.append(text);
    dl.addEventListener('click', (e) => {
      e.preventDefault();
      e.stopPropagation();
      rc.command('download-attachment', part, dl, e);
    });
    li.append(dl);
  }
}

export const readingActions = {
  init() {
    const rc = window.rcmail;
    if (!rc || rc.env.task !== 'mail' || !['show', 'preview'].includes(rc.env.action)) return;
    for (const btn of document.querySelectorAll('.gm-reply-actions [data-gm-command]')) {
      btn.addEventListener('click', (e) => {
        e.preventDefault();
        commandTarget(rc).command(btn.dataset.gmCommand, '', btn, e);
      });
    }
    decorateAttachments(rc);
  },
};
