/* MoreOrderz Capture (THE BIG PLAN 2.3) – the right-click menu. What is chosen is kept for the side panel, which does the rest there. */
importScripts('config.js');
const MENU = [
  ['sel', 'Send “%s” to MoreOrderz', ['selection']],
  ['img', 'Send this picture to MoreOrderz', ['image']],
  ['link', 'Send this link to MoreOrderz', ['link']],
  ['page', 'Send this page to MoreOrderz', ['page']],
  ['cut', 'Cut a part of the screen → MoreOrderz', ['page', 'selection', 'image', 'link', 'frame']],
];
chrome.runtime.onInstalled.addListener(() => {
  chrome.contextMenus.removeAll(() => MENU.forEach(([id, title, contexts]) => chrome.contextMenus.create({ id, title, contexts })));
});
// the toolbar icon opens the side panel – set on every start (not only on install), and opened by hand if Chrome ignores it (owner 04-12 15:41)
chrome.sidePanel.setPanelBehavior({ openPanelOnActionClick: true }).catch(() => {});
chrome.action.onClicked.addListener(tab => { chrome.sidePanel.open({ windowId: tab.windowId }).catch(() => {}); });
const hand = async item => { await chrome.storage.session.set({ pending: { ...item, at: Date.now() } }); chrome.runtime.sendMessage({ pending: true }).catch(() => {}); };
chrome.contextMenus.onClicked.addListener((info, tab) => {
  chrome.sidePanel.open({ windowId: tab.windowId }).catch(() => {});      // first, while the click still counts
  const page = tab.url || '', title = tab.title || '';
  if (info.menuItemId === 'sel') return hand({ type: 'text', text: info.selectionText || '', page, title });
  if (info.menuItemId === 'img') return hand({ type: 'image', src: info.srcUrl || '', page, title });
  if (info.menuItemId === 'link') return hand({ type: 'link', link: info.linkUrl || '', page, title });
  if (info.menuItemId === 'page') {
    chrome.scripting.executeScript({ target: { tabId: tab.id }, func: () => (document.body ? document.body.innerText : '').slice(0, 20000) })
      .then(r => hand({ type: 'page', link: page, text: (r && r[0] && r[0].result) || '', page, title }))
      .catch(() => hand({ type: 'page', link: page, text: '', page, title }));
    return;
  }
  if (info.menuItemId === 'cut') chrome.tabs.captureVisibleTab(tab.windowId, { format: 'png' }).then(d => hand({ type: 'cut', data: d, page, title })).catch(e => hand({ type: 'error', text: 'The screen could not be taken: ' + e.message }));
});
