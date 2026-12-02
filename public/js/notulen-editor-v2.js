/**
 * NotulenWorkstationV2 — Google Docs-style Multi-Page A4 Pagination & Inline Image Editor
 * Runs independently alongside compiled app.js (which skips #office-workstation when data-initialized="true").
 */
(function () {
    'use strict';

    const escapeOfficeHtml = (str) => String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');

    const registerCleanup = (fn) => {
        if (typeof window.registerSiperapatCleanup === 'function') {
            window.registerSiperapatCleanup(fn);
        }
    };

    const NotulenWorkstationV2 = {
        init() {
            const workstation = document.querySelector('#office-workstation');
            if (!workstation || workstation.dataset.v2Initialized === 'true') return;
            workstation.dataset.v2Initialized = 'true';
            workstation.dataset.initialized = 'true';

            const pageAc = new AbortController();
            registerCleanup(() => pageAc.abort());

            const ribbon = workstation.querySelector('.word-editor-ribbon');
            const zoomContainer = workstation.querySelector('#office-zoom-container');
            const deskCanvas = workstation.querySelector('.office-desk-canvas');
            const s1Container = workstation.querySelector('#sheet-seksi-1-container');
            const s1NWrap = workstation.querySelector('#sheet-section-notulensi-wrapper');
            const s1KWrap = workstation.querySelector('#sheet-section-kesimpulan-wrapper');
            const seksi2Wrapper = workstation.querySelector('#sheet-seksi-2-wrapper');
            const continuationContainer = workstation.querySelector('#dynamic-continuation-sheets');
            const sigWrapper = workstation.querySelector('#sheet-pengesahan-final');
            const docAnnex = workstation.querySelector('#sheet-documentation-annex');
            const separator1 = workstation.querySelector('#page-separator-1');

            const notulensiBox = workstation.querySelector('#notulensi-content');
            const kesimpulanBox = workstation.querySelector('#kesimpulan-content');
            const notulensiHidden = workstation.querySelector('#notulensi-hidden');
            const kesimpulanHidden = workstation.querySelector('#kesimpulan-hidden');
            const form = workstation.querySelector('#notulen-form') || workstation.querySelector('form');

            const agendaId = workstation.dataset.agendaId || '';
            const imageUploadUrl = workstation.dataset.imageUploadUrl || '';
            const draftStorageKey = agendaId ? `siperapat_notulen_draft_${agendaId}` : null;

            let activeBox = notulensiBox;
            let activeHidden = notulensiHidden;
            let savedRange = null;
            let selectedImageEl = null;
            let isSubmittingForm = false;
            let isHandlingPaste = false;
            let localBackupTimer = null;
            let splitGroupSeq = 1;
            window.__officeDirtyState = false;

            const statusWordsEl = workstation.querySelector('#office-status-words');
            const statusSaveStateEl = workstation.querySelector('#office-status-save-state');
            const statusSaveDotEl = workstation.querySelector('#office-status-save-dot');
            const statusSaveLabelEl = workstation.querySelector('#office-status-save-label');
            const topSaveStatusEl = workstation.querySelector('#office-top-save-status');
            const rulerEl = workstation.querySelector('#office-document-ruler');
            const statusBarEl = workstation.querySelector('#office-status-bar');
            const statusSizeEl = workstation.querySelector('#office-status-size');
            const statusPageEl = workstation.querySelector('#office-status-page');
            const statusZoomEl = workstation.querySelector('#office-status-zoom');
            const titleEl = workstation.querySelector('.doc-running-header strong');
            const agendaTitle = workstation.dataset.agendaTitle || (titleEl ? titleEl.textContent : 'Agenda Rapat');

            const updateSaveStateUI = (dirty, savedTimeLabel = null) => {
                window.__officeDirtyState = Boolean(dirty);
                if (statusSaveStateEl && statusSaveDotEl && statusSaveLabelEl) {
                    if (window.__officeDirtyState) {
                        statusSaveStateEl.className = 'inline-flex items-center gap-1.5 text-amber-400 font-semibold';
                        statusSaveDotEl.className = 'w-1.5 h-1.5 rounded-full bg-amber-400 animate-pulse';
                        statusSaveLabelEl.textContent = 'Perubahan Belum Disimpan';
                    } else {
                        statusSaveStateEl.className = 'inline-flex items-center gap-1.5 text-emerald-400 font-semibold';
                        statusSaveDotEl.className = 'w-1.5 h-1.5 rounded-full bg-emerald-400';
                        statusSaveLabelEl.textContent = savedTimeLabel ? `Tersimpan pada ${savedTimeLabel}` : 'Tersimpan';
                    }
                }
                if (topSaveStatusEl) {
                    if (window.__officeDirtyState) {
                        topSaveStatusEl.className = 'hidden sm:inline-flex items-center gap-1.5 text-[11px] font-semibold text-amber-700 px-2';
                        topSaveStatusEl.textContent = 'Belum disimpan';
                    } else if (savedTimeLabel) {
                        topSaveStatusEl.className = 'hidden sm:inline-flex items-center gap-1.5 text-[11px] font-semibold text-emerald-700 px-2';
                        topSaveStatusEl.textContent = `Tersimpan pada ${savedTimeLabel}`;
                    } else {
                        topSaveStatusEl.className = 'hidden sm:inline-flex items-center gap-1.5 text-[11px] font-semibold text-slate-500 px-2';
                        topSaveStatusEl.textContent = '';
                    }
                }
            };

            const scheduleLocalDraftBackup = (nHtml, kHtml) => {
                if (!draftStorageKey) return;
                clearTimeout(localBackupTimer);
                localBackupTimer = setTimeout(() => {
                    try {
                        localStorage.setItem(draftStorageKey, JSON.stringify({
                            notulensi: nHtml,
                            kesimpulan: kHtml,
                            savedAt: new Date().toISOString(),
                        }));
                    } catch (e) {}
                }, 800);
            };

            const clearLocalDraftBackup = () => {
                clearTimeout(localBackupTimer);
                if (!draftStorageKey) return;
                try {
                    localStorage.removeItem(draftStorageKey);
                } catch (e) {}
            };

            window.addEventListener('office:dirty-change', (e) => {
                updateSaveStateUI(e.detail?.dirty ?? true);
            }, { signal: pageAc.signal });

            const updateWordCounter = () => {
                if (!statusWordsEl) return;
                let combinedText = '';
                workstation.querySelectorAll('.office-editable-box').forEach(b => {
                    combinedText += ' ' + (b.innerText || '');
                });
                const words = combinedText.trim() ? combinedText.trim().split(/\s+/).filter(Boolean).length : 0;
                statusWordsEl.textContent = `${words} Kata`;
            };

            // Merge split lists / tables / paragraphs when serializing HTML across continuation boxes
            const serializeEditorBoxes = (editorType) => {
                const boxes = Array.from(workstation.querySelectorAll(`[data-editor="${editorType}"]`));
                if (boxes.length === 0) return '';

                const tempRoot = document.createElement('div');
                boxes.forEach((box) => {
                    const clone = box.cloneNode(true);
                    clone.querySelectorAll('[data-v2-caret-marker]').forEach((m) => m.remove());
                    clone.querySelectorAll('img.is-selected-image').forEach((img) => {
                        img.classList.remove('is-selected-image');
                        if (!img.getAttribute('class')) img.removeAttribute('class');
                    });

                    Array.from(clone.childNodes).forEach((node) => {
                        if (node.nodeType === Node.ELEMENT_NODE) {
                            const splitId = node.dataset?.splitGroup;
                            if (splitId) {
                                const prevMatch = tempRoot.querySelector(`[data-split-group="${splitId}"]`);
                                if (prevMatch) {
                                    const tag = node.tagName.toLowerCase();
                                    if (tag === 'ul' || tag === 'ol') {
                                        while (node.firstChild) prevMatch.appendChild(node.firstChild);
                                        return;
                                    }
                                    if (tag === 'table') {
                                        const prevBody = prevMatch.querySelector('tbody') || prevMatch;
                                        node.querySelectorAll('[data-cloned-thead="true"]').forEach(th => th.remove());
                                        const srcBody = node.querySelector('tbody') || node;
                                        while (srcBody.firstChild) prevBody.appendChild(srcBody.firstChild);
                                        return;
                                    }
                                    if (tag === 'p' || tag === 'div') {
                                        const prevText = prevMatch.textContent || '';
                                        const nextText = node.textContent || '';
                                        if (nextText.trim() !== '' && prevText.length > 0 && !/\s$/.test(prevText) && !/^\s/.test(nextText)) {
                                            prevMatch.appendChild(document.createTextNode(' '));
                                        }
                                        while (node.firstChild) prevMatch.appendChild(node.firstChild);
                                        return;
                                    }
                                }
                            }
                        }
                        tempRoot.appendChild(node);
                    });
                });

                tempRoot.querySelectorAll('[data-split-group]').forEach((el) => {
                    el.removeAttribute('data-split-group');
                });
                tempRoot.querySelectorAll('[data-cloned-thead]').forEach((el) => el.remove());

                const html = tempRoot.innerHTML.trim();
                if (!html || html === '<p><br></p>' || html === '<br>') {
                    return '';
                }
                return html;
            };

            const syncContent = (markDirty = false) => {
                const joinedN = serializeEditorBoxes('notulensi');
                if (notulensiHidden) notulensiHidden.value = joinedN;

                const joinedK = serializeEditorBoxes('kesimpulan');
                if (kesimpulanHidden) kesimpulanHidden.value = joinedK;

                updateWordCounter();
                if (markDirty) {
                    updateSaveStateUI(true);
                    scheduleLocalDraftBackup(joinedN, joinedK);
                }
            };

            const getSelectionElement = () => {
                const sel = window.getSelection();
                if (!sel || sel.rangeCount === 0) return null;
                const node = sel.anchorNode;
                if (!node) return null;
                return node.nodeType === Node.TEXT_NODE ? node.parentElement : node;
            };

            const getActiveTableCell = () => {
                const el = getSelectionElement();
                if (!el || !activeBox || !activeBox.contains(el)) return null;
                const cell = el.closest('td, th');
                return cell && activeBox.contains(cell) ? cell : null;
            };

            const clearImageSelection = () => {
                workstation.querySelectorAll('.office-editable-box img.is-selected-image').forEach((img) => {
                    img.classList.remove('is-selected-image');
                });
                selectedImageEl = null;
                const imgCtx = ribbon?.querySelector('#word-image-context-group');
                if (imgCtx) imgCtx.classList.add('hidden');
            };

            const selectImageElement = (imgEl) => {
                if (!imgEl || !workstation.contains(imgEl)) return;
                clearImageSelection();
                selectedImageEl = imgEl;
                imgEl.classList.add('is-selected-image');
                const parentBox = imgEl.closest('.office-editable-box');
                if (parentBox) {
                    setActiveEditor(parentBox, parentBox.dataset.editor === 'kesimpulan' ? kesimpulanHidden : notulensiHidden);
                }
                const imgCtx = ribbon?.querySelector('#word-image-context-group');
                if (imgCtx) {
                    imgCtx.classList.remove('hidden');
                    const curWidth = imgEl.style.width || '';
                    imgCtx.querySelectorAll('[data-action="imgSize"]').forEach((b) => {
                        b.classList.toggle('is-active', b.dataset.size === curWidth);
                    });
                }
            };

            const updateActiveStates = () => {
                if (!ribbon) return;
                const commands = [
                    'bold', 'italic', 'underline', 'strikeThrough',
                    'justifyLeft', 'justifyCenter', 'justifyRight', 'justifyFull',
                    'insertUnorderedList', 'insertOrderedList',
                    'superscript', 'subscript'
                ];
                commands.forEach(cmd => {
                    const btn = ribbon.querySelector(`button[data-command="${cmd}"]`);
                    if (btn) {
                        try {
                            btn.classList.toggle('is-active', Boolean(document.queryCommandState(cmd)));
                        } catch (e) {}
                    }
                });

                const selEl = getSelectionElement();
                const inActiveBox = Boolean(selEl && activeBox && activeBox.contains(selEl));

                const formatSelect = ribbon.querySelector('select[data-command="formatBlock"]');
                let currentBlock = '';
                try {
                    currentBlock = (document.queryCommandValue('formatBlock') || '').toLowerCase();
                } catch (e) {}
                if (!currentBlock && inActiveBox) {
                    const blockAncestor = selEl.closest('h2, h3, h4, blockquote, p');
                    if (blockAncestor && activeBox.contains(blockAncestor)) {
                        currentBlock = blockAncestor.tagName.toLowerCase();
                    }
                }
                if (formatSelect) {
                    formatSelect.value = ['h2', 'h3', 'h4', 'p', 'blockquote'].includes(currentBlock) ? currentBlock : 'p';
                }

                const blockquoteBtn = ribbon.querySelector('button[data-command="blockquote"]');
                if (blockquoteBtn) {
                    const inBlockquote = currentBlock === 'blockquote' || Boolean(inActiveBox && selEl.closest('blockquote'));
                    blockquoteBtn.classList.toggle('is-active', inBlockquote);
                }

                const fontSizeSelect = ribbon.querySelector('select[data-action="fontSize"]');
                if (fontSizeSelect) {
                    let fontSizeVal = '';
                    try {
                        fontSizeVal = String(document.queryCommandValue('fontSize') || '').trim();
                    } catch (e) {}
                    if (!fontSizeVal && inActiveBox) {
                        const fontAncestor = selEl.closest('font[size]');
                        if (fontAncestor && activeBox.contains(fontAncestor)) {
                            fontSizeVal = fontAncestor.getAttribute('size') || '';
                        }
                    }
                    fontSizeSelect.value = ['1', '2', '3', '4', '5', '6'].includes(fontSizeVal) ? fontSizeVal : '';
                }

                const linkBtn = ribbon.querySelector('button[data-action="insertLink"]');
                if (linkBtn) {
                    const inLink = Boolean(inActiveBox && selEl.closest('a[href]'));
                    linkBtn.classList.toggle('is-active', inLink);
                }

                const tableContextGroup = ribbon.querySelector('#word-table-context-group');
                if (tableContextGroup) {
                    const activeCell = getActiveTableCell();
                    tableContextGroup.classList.toggle('hidden', !activeCell);
                }
            };

            const setActiveEditor = (box, hidden) => {
                activeBox = box;
                activeHidden = hidden;
                workstation.querySelectorAll('.office-editable-box').forEach(b => {
                    b.classList.remove('is-active-editor');
                });
                if (box) box.classList.add('is-active-editor');
                updateActiveStates();
            };

            // 1. Fixed A4 Paper Format Enforcement
            const setPaperSize = () => {
                workstation.querySelectorAll('.office-paper-sheet').forEach(sheet => {
                    sheet.classList.remove('paper-f4', 'is-sheet-overflow');
                    sheet.classList.add('paper-a4');
                });
                workstation.querySelectorAll('.office-page-gap').forEach(gap => gap.classList.remove('gap-f4'));
                if (rulerEl) {
                    rulerEl.classList.remove('paper-f4', 'ruler-f4');
                    rulerEl.classList.add('paper-a4');
                }
                if (statusBarEl) {
                    statusBarEl.classList.remove('paper-f4', 'status-f4');
                    statusBarEl.classList.add('paper-a4');
                }
                if (statusSizeEl) {
                    statusSizeEl.textContent = 'A4 (210 × 297 mm)';
                }
            };

            // 2. Zoom & Scaling Controls
            const zoomButtons = workstation.querySelectorAll('[data-zoom]');
            let currentZoomMode = window.innerWidth < 768 ? 'fit' : '100';
            let currentZoomScale = 1;

            const updateZoomCompensation = () => {
                if (!zoomContainer) return;
                zoomContainer.style.marginBottom = '0px';
                const unscaledHeight = zoomContainer.offsetHeight;
                if (unscaledHeight > 0 && currentZoomScale !== 1) {
                    const heightDiff = Math.round(unscaledHeight * (currentZoomScale - 1));
                    zoomContainer.style.marginBottom = `${heightDiff}px`;
                }
                if (rulerEl) {
                    rulerEl.style.transformOrigin = 'top center';
                    rulerEl.style.transform = currentZoomScale === 1 ? 'none' : `scaleX(${currentZoomScale})`;
                }
            };

            const setZoom = (zoomVal) => {
                if (!zoomContainer) return;
                currentZoomMode = zoomVal;
                zoomButtons.forEach(b => b.classList.remove('active-zoom', 'bg-slate-900', 'text-white'));
                const activeBtn = workstation.querySelector(`[data-zoom="${zoomVal}"]`);
                if (activeBtn) activeBtn.classList.add('active-zoom', 'bg-slate-900', 'text-white');

                let currentZoomText = `Zoom: ${zoomVal}%`;
                if (zoomVal === 'fit') {
                    const canvasWidth = deskCanvas ? deskCanvas.clientWidth - 48 : window.innerWidth;
                    const firstSheet = workstation.querySelector('.office-paper-sheet');
                    const sheetWidthPx = firstSheet ? firstSheet.offsetWidth : 794;
                    currentZoomScale = Math.min(1, Math.max(0.4, canvasWidth / sheetWidthPx));
                    zoomContainer.style.transform = `scale(${currentZoomScale})`;
                    currentZoomText = `Zoom: Sesuaikan (${Math.round(currentZoomScale * 100)}%)`;
                } else {
                    currentZoomScale = parseFloat(zoomVal) / 100;
                    zoomContainer.style.transform = currentZoomScale === 1 ? 'none' : `scale(${currentZoomScale})`;
                }
                if (statusZoomEl) statusZoomEl.textContent = currentZoomText;
                updateZoomCompensation();
            };

            zoomButtons.forEach(btn => {
                btn.addEventListener('click', (e) => {
                    e.preventDefault();
                    setZoom(btn.dataset.zoom);
                });
            });
            setZoom(currentZoomMode);

            // 2.1. Viewport Scroll Detection
            const handleScroll = () => {
                const curSheets = workstation.querySelectorAll('.office-paper-sheet');
                if (curSheets.length === 0 || !statusPageEl) return;
                const midY = window.innerHeight / 2;
                let activePage = 1;
                curSheets.forEach((sheet, idx) => {
                    const rect = sheet.getBoundingClientRect();
                    if (rect.top <= midY && rect.bottom >= midY) {
                        activePage = idx + 1;
                    }
                });
                statusPageEl.textContent = `Halaman ${activePage} dari ${curSheets.length}`;
            };
            window.addEventListener('scroll', handleScroll, { passive: true, signal: pageAc.signal });
            if (deskCanvas) {
                deskCanvas.addEventListener('scroll', handleScroll, { passive: true, signal: pageAc.signal });
            }

            // 2.2 DOM Bookmark Caret Preservation Across Continuation Reflow
            const cleanupCaretBookmarks = () => {
                workstation.querySelectorAll('[data-v2-caret-marker="1"]').forEach((marker) => {
                    const parent = marker.parentNode;
                    const prev = marker.previousSibling;
                    const next = marker.nextSibling;
                    marker.remove();
                    if (parent && prev && next && prev.nodeType === Node.TEXT_NODE && next.nodeType === Node.TEXT_NODE) {
                        prev.nodeValue += next.nodeValue;
                        next.remove();
                    }
                });
            };

            const insertCaretBookmark = () => {
                cleanupCaretBookmarks();
                const sel = window.getSelection();
                if (!sel || sel.rangeCount === 0) return false;
                const focusedBox = document.activeElement?.closest?.('.office-editable-box') || activeBox;
                const range = sel.getRangeAt(0);
                if (!focusedBox || !workstation.contains(focusedBox) || !focusedBox.contains(range.endContainer)) {
                    return false;
                }

                try {
                    const marker = document.createElement('span');
                    marker.dataset.v2CaretMarker = '1';
                    marker.setAttribute('aria-hidden', 'true');
                    marker.style.cssText = 'display:inline;width:0;height:0;overflow:hidden;pointer-events:none;';

                    const cloned = range.cloneRange();
                    cloned.collapse(false);
                    if (cloned.startContainer.nodeType === Node.ELEMENT_NODE && cloned.startContainer.tagName === 'IMG') {
                        const imgRange = document.createRange();
                        imgRange.setStartAfter(cloned.startContainer);
                        imgRange.collapse(true);
                        imgRange.insertNode(marker);
                    } else {
                        cloned.insertNode(marker);
                    }
                    return true;
                } catch (e) {
                    return false;
                }
            };

            const restoreCaretBookmark = () => {
                const marker = workstation.querySelector('[data-v2-caret-marker="1"]');
                if (!marker) return;

                const targetBox = marker.closest('.office-editable-box');
                if (targetBox) {
                    try {
                        targetBox.focus({ preventScroll: true });
                    } catch (e) {
                        targetBox.focus();
                    }
                    setActiveEditor(targetBox, targetBox.dataset.editor === 'kesimpulan' ? kesimpulanHidden : notulensiHidden);
                }

                try {
                    const sel = window.getSelection();
                    const range = document.createRange();
                    range.setStartBefore(marker);
                    range.collapse(true);

                    const prev = marker.previousSibling;
                    const next = marker.nextSibling;
                    marker.remove();

                    if (prev && next && prev.nodeType === Node.TEXT_NODE && next.nodeType === Node.TEXT_NODE) {
                        const joinOffset = (prev.nodeValue || '').length;
                        prev.nodeValue = (prev.nodeValue || '') + (next.nodeValue || '');
                        next.remove();
                        range.setStart(prev, joinOffset);
                        range.collapse(true);
                    }

                    sel.removeAllRanges();
                    sel.addRange(range);
                } catch (e) {
                    marker.remove();
                }
            };

            // 2.3 Zoom-Independent Geometry Measurement Helpers
            const getTopInSheet = (sheet, element) => {
                if (!sheet || !element) return 0;
                const sheetRect = sheet.getBoundingClientRect();
                const elRect = element.getBoundingClientRect();
                const scale = sheet.offsetWidth > 0 ? (sheetRect.width / sheet.offsetWidth) : 1;
                return (elRect.top - sheetRect.top) / (scale || 1);
            };

            const getBottomInSheet = (sheet, element) => {
                if (!sheet || !element) return 0;
                const sheetRect = sheet.getBoundingClientRect();
                const elRect = element.getBoundingClientRect();
                const scale = sheet.offsetWidth > 0 ? (sheetRect.width / sheet.offsetWidth) : 1;
                return (elRect.bottom - sheetRect.top) / (scale || 1);
            };

            const getMaxContentBottom = (sheet) => {
                const w = sheet && sheet.offsetWidth > 0 ? sheet.offsetWidth : 794;
                const pageHeight = w * (297 / 210);
                const footerReserve = w * (26 / 210);
                return pageHeight - footerReserve;
            };

            const isExceedingMargin = (sheet, element, extraPx = 0) => {
                if (!sheet || !element) return false;
                return (getBottomInSheet(sheet, element) + extraPx) > getMaxContentBottom(sheet);
            };

            // Normalize loose inline / bare text children into block elements so every item paginates cleanly
            const normalizeBlockChildren = (box) => {
                const blockTagSet = new Set(['P', 'DIV', 'H1', 'H2', 'H3', 'H4', 'UL', 'OL', 'BLOCKQUOTE', 'TABLE', 'HR']);
                const snapshot = Array.from(box.childNodes);
                let inlineRun = [];

                const flushRun = (beforeNode) => {
                    const meaningful = inlineRun.some(n =>
                        (n.nodeType === Node.TEXT_NODE && n.textContent.trim() !== '') ||
                        (n.nodeType === Node.ELEMENT_NODE && (n.tagName !== 'BR' || n.dataset?.v2CaretMarker === '1'))
                    );
                    if (!meaningful) {
                        inlineRun.forEach(n => n.remove());
                        inlineRun = [];
                        return;
                    }
                    const p = document.createElement('p');
                    box.insertBefore(p, beforeNode || null);
                    inlineRun.forEach(n => p.appendChild(n));
                    inlineRun = [];
                };

                snapshot.forEach((node) => {
                    if (node.nodeType === Node.ELEMENT_NODE && blockTagSet.has(node.tagName)) {
                        flushRun(node);
                    } else if (node.nodeType === Node.ELEMENT_NODE && node.tagName === 'BR') {
                        if (inlineRun.length > 0) {
                            flushRun(node);
                        }
                        node.remove();
                    } else {
                        inlineRun.push(node);
                    }
                });
                flushRun(null);
            };

            // Remove surplus trailing empty <p>/<div> blocks (without caret) left after bulk deletion
            const trimExcessTrailingEmptyBlocks = (box) => {
                if (!box) return;
                while (box.lastElementChild) {
                    const last = box.lastElementChild;
                    const tag = last.tagName?.toLowerCase();
                    if (tag !== 'p' && tag !== 'div') break;
                    if (last.textContent.trim() !== '') break;
                    if (last.querySelector('img, table, hr, [data-v2-caret-marker="1"]')) break;
                    if (box.children.length > 1 || box.dataset.editor === 'notulensi') {
                        last.remove();
                    } else {
                        break;
                    }
                }
            };

            // Reclaim all continuation boxes back into their primary editable box and re-merge split blocks
            const reclaimEditorContinuations = (editorType, primaryBox) => {
                if (!primaryBox) return;
                const contBoxes = Array.from(workstation.querySelectorAll(`[data-editor="${editorType}"][data-continuation="true"]`));
                contBoxes.forEach((contBox) => {
                    while (contBox.firstChild) {
                        const child = contBox.firstChild;
                        if (child.nodeType === Node.ELEMENT_NODE && child.dataset?.splitGroup) {
                            const splitId = child.dataset.splitGroup;
                            const existing = primaryBox.querySelector(`[data-split-group="${splitId}"]`);
                            if (existing) {
                                const tag = child.tagName.toLowerCase();
                                if (tag === 'ul' || tag === 'ol') {
                                    while (child.firstChild) existing.appendChild(child.firstChild);
                                    child.remove();
                                    continue;
                                }
                                if (tag === 'table') {
                                    child.querySelectorAll('[data-cloned-thead="true"]').forEach(th => th.remove());
                                    const dstBody = existing.querySelector('tbody') || existing;
                                    const srcBody = child.querySelector('tbody') || child;
                                    while (srcBody.firstChild) dstBody.appendChild(srcBody.firstChild);
                                    child.remove();
                                    continue;
                                }
                                if (tag === 'p' || tag === 'div') {
                                    const prevText = existing.textContent || '';
                                    const nextText = child.textContent || '';
                                    if (nextText.trim() !== '' && prevText.length > 0 && !/\s$/.test(prevText) && !/^\s/.test(nextText)) {
                                        existing.appendChild(document.createTextNode(' '));
                                    }
                                    while (child.firstChild) existing.appendChild(child.firstChild);
                                    child.remove();
                                    continue;
                                }
                            }
                        }
                        primaryBox.appendChild(child);
                    }
                    contBox.remove();
                });

                primaryBox.querySelectorAll('[data-split-group]').forEach(el => el.removeAttribute('data-split-group'));
                primaryBox.querySelectorAll('[data-cloned-thead]').forEach(el => el.remove());
            };

            const reclaimAttendanceContinuations = () => {
                const masterTable = document.getElementById('sheet-attendance-table');
                const masterBody = masterTable?.querySelector('tbody');
                workstation.querySelectorAll('.office-attendance-cont-table').forEach((contTable) => {
                    const contBody = contTable.querySelector('tbody');
                    if (masterBody && contBody) {
                        while (contBody.firstChild) {
                            masterBody.appendChild(contBody.firstChild);
                        }
                    }
                    contTable.remove();
                });
            };

            const reclaimDocumentationContinuations = () => {
                const masterBody = document.getElementById('sheet-documentation-tbody');
                workstation.querySelectorAll('.office-doc-cont-table').forEach((contTable) => {
                    const contBody = contTable.querySelector('tbody');
                    if (masterBody && contBody) {
                        while (contBody.firstChild) {
                            masterBody.appendChild(contBody.firstChild);
                        }
                    }
                    contTable.remove();
                });
            };

            // Split a single long <p>/<div> crossing bottom margin using DOM Range (preserves bold/italic/links)
            const splitLongParagraphAtMargin = (sheet, paraEl, boxBottomPadPx) => {
                if (!paraEl || paraEl.querySelector('table, img, ul, ol')) return null;
                const text = paraEl.textContent || '';
                if (text.trim().split(/\s+/).filter(Boolean).length < 4) return null;

                const maxBottom = getMaxContentBottom(sheet) - boxBottomPadPx;
                const scale = sheet.offsetWidth > 0 ? (sheet.getBoundingClientRect().width / sheet.offsetWidth) : 1;
                const sheetTop = sheet.getBoundingClientRect().top;

                const points = [];
                const walker = document.createTreeWalker(paraEl, NodeFilter.SHOW_TEXT, null);
                let tn;
                while ((tn = walker.nextNode())) {
                    const val = tn.nodeValue || '';
                    const re = /\s+/g;
                    let m;
                    while ((m = re.exec(val)) !== null) {
                        if (m.index > 0 || points.length > 0) {
                            points.push({ node: tn, offset: m.index });
                        }
                    }
                    if (val.length > 0) {
                        points.push({ node: tn, offset: val.length });
                    }
                }
                if (points.length < 3) return null;

                let low = 0;
                let high = points.length - 1;
                let bestFit = -1;

                while (low <= high) {
                    const mid = (low + high) >> 1;
                    const pt = points[mid];
                    try {
                        const r = document.createRange();
                        r.setStart(paraEl, 0);
                        r.setEnd(pt.node, pt.offset);
                        const rect = r.getBoundingClientRect();
                        const bottomInSheet = (rect.bottom - sheetTop) / (scale || 1);
                        if (bottomInSheet <= maxBottom) {
                            bestFit = mid;
                            low = mid + 1;
                        } else {
                            high = mid - 1;
                        }
                    } catch (e) {
                        break;
                    }
                }

                if (bestFit <= 0 || bestFit >= points.length - 1) return null;

                const splitPt = points[bestFit];
                const splitId = paraEl.dataset.splitGroup || `p-${splitGroupSeq++}`;
                paraEl.dataset.splitGroup = splitId;

                const tailRange = document.createRange();
                tailRange.setStart(splitPt.node, splitPt.offset);
                tailRange.setEndAfter(paraEl.lastChild);
                const extractedFrag = tailRange.extractContents();

                // Trim leading space in extracted fragment
                if (extractedFrag.firstChild && extractedFrag.firstChild.nodeType === Node.TEXT_NODE) {
                    extractedFrag.firstChild.nodeValue = extractedFrag.firstChild.nodeValue.replace(/^\s+/, '');
                }
                if (!extractedFrag.textContent.trim()) return null;

                const contPara = paraEl.cloneNode(false);
                contPara.dataset.splitGroup = splitId;
                contPara.appendChild(extractedFrag);

                return contPara;
            };

            let reflowTimer = null;
            const debouncedReflow = (delay = 280) => {
                clearTimeout(reflowTimer);
                reflowTimer = setTimeout(() => {
                    paginationEngine.reflow();
                }, delay);
            };

            const paginationEngine = {
                isReflowing: false,

                reflow() {
                    if (this.isReflowing) return;
                    this.isReflowing = true;
                    const MAX_PAGES = 40;

                    try {
                        const sheet1 = workstation.querySelector('.office-paper-sheet[data-page="1"]');
                        if (!sheet1) return;

                        const hadCaretBookmark = insertCaretBookmark();
                        const savedSelectedImgSrc = selectedImageEl ? selectedImageEl.getAttribute('src') : null;

                        // 1. Reclaim everything cleanly back to canonical Page 1 slots
                        reclaimEditorContinuations('notulensi', notulensiBox);
                        reclaimEditorContinuations('kesimpulan', kesimpulanBox);
                        reclaimAttendanceContinuations();
                        reclaimDocumentationContinuations();

                        if (notulensiBox) {
                            normalizeBlockChildren(notulensiBox);
                            trimExcessTrailingEmptyBlocks(notulensiBox);
                        }
                        if (kesimpulanBox) {
                            normalizeBlockChildren(kesimpulanBox);
                            trimExcessTrailingEmptyBlocks(kesimpulanBox);
                        }

                        if (s1KWrap && s1Container && s1KWrap.parentNode !== s1Container) {
                            s1Container.appendChild(s1KWrap);
                        }
                        if (sigWrapper && sigWrapper.parentNode) sigWrapper.parentNode.removeChild(sigWrapper);
                        if (seksi2Wrapper && seksi2Wrapper.parentNode) seksi2Wrapper.parentNode.removeChild(seksi2Wrapper);
                        if (docAnnex && docAnnex.parentNode) docAnnex.parentNode.removeChild(docAnnex);
                        if (continuationContainer) continuationContainer.innerHTML = '';

                        const standaloneSigHeader = sigWrapper?.querySelector('#sheet-signature-standalone-header');
                        if (standaloneSigHeader) standaloneSigHeader.remove();

                        // Sync visibility with Document Config checkboxes
                        const isConfigChecked = (name) => {
                            const modal = document.getElementById('modal-notulen-document-config');
                            if (!modal) return true;
                            const input = modal.querySelector(`input[type="checkbox"][name="${name}"]`);
                            return input ? input.checked : true;
                        };
                        const showNotulensi = isConfigChecked('show_notulensi');
                        const showKesimpulan = isConfigChecked('show_kesimpulan');

                        if (s1NWrap) s1NWrap.style.display = showNotulensi ? '' : 'none';
                        if (s1KWrap) s1KWrap.style.display = showKesimpulan ? '' : 'none';
                        if (s1Container) s1Container.style.display = (showNotulensi || showKesimpulan) ? '' : 'none';

                        const createContinuationSheet = (pageNum) => {
                            const sheet = document.createElement('div');
                            sheet.className = 'office-paper-sheet paper-a4';
                            sheet.dataset.page = String(pageNum);
                            sheet.innerHTML = `
                                <div class="doc-running-header">
                                    <span class="truncate max-w-sm">Berita Acara Rapat: <strong>${escapeOfficeHtml(agendaTitle)}</strong></span>
                                    <span class="doc-page-number font-bold shrink-0">Halaman ${pageNum}</span>
                                </div>
                                <div class="continuation-content-area" style="flex: 1 1 auto; display: flex; flex-direction: column; gap: 6pt;">
                                </div>
                                <div class="doc-running-footer">
                                    <span>SIPERAPAT &bull; LLDIKTI Wilayah X</span>
                                    <span class="doc-page-number font-bold">Halaman ${pageNum}</span>
                                </div>
                            `;
                            return sheet;
                        };

                        const createPageSeparator = (targetPageNum) => {
                            const sep = document.createElement('div');
                            sep.className = 'office-page-separator';
                            sep.setAttribute('aria-hidden', 'true');
                            sep.innerHTML = `
                                <div class="office-page-gap">
                                    <div class="gap-line"></div>
                                    <div class="gap-indicator">
                                        <svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                                        <span class="gap-indicator-text">Pemisah Halaman &bull; Menuju Halaman ${targetPageNum}</span>
                                    </div>
                                    <div class="gap-line"></div>
                                </div>
                            `;
                            return sep;
                        };

                        const appendToSheet = (sheet, el) => {
                            if (sheet === sheet1) {
                                sheet1.insertBefore(el, sheet1.querySelector('.doc-running-footer'));
                            } else {
                                const ca = sheet.querySelector('.continuation-content-area');
                                if (ca) {
                                    ca.appendChild(el);
                                } else {
                                    sheet.insertBefore(el, sheet.querySelector('.doc-running-footer'));
                                }
                            }
                        };

                        let nextPageNum = 2;
                        const addNewSheet = () => {
                            if (!continuationContainer || nextPageNum > MAX_PAGES) return null;
                            if (continuationContainer.querySelectorAll('.office-paper-sheet').length > 0) {
                                continuationContainer.appendChild(createPageSeparator(nextPageNum));
                            }
                            const sh = createContinuationSheet(nextPageNum);
                            continuationContainer.appendChild(sh);
                            nextPageNum++;
                            return sh;
                        };

                        const createContEditableBox = (editorType, pageNum) => {
                            const box = document.createElement('div');
                            box.className = 'office-editable-box prose-gov office-editable-continuation';
                            box.setAttribute('contenteditable', 'true');
                            box.dataset.editor = editorType;
                            box.dataset.continuation = 'true';
                            box.dataset.page = String(pageNum);
                            return box;
                        };

                        const getLastSheet = () => {
                            if (!continuationContainer) return sheet1;
                            const contSheets = continuationContainer.querySelectorAll('.office-paper-sheet');
                            return contSheets.length > 0 ? contSheets[contSheets.length - 1] : sheet1;
                        };

                        const sheetHasPriorContent = (sheet) => {
                            if (sheet === sheet1) return true;
                            const ca = sheet.querySelector('.continuation-content-area');
                            return ca ? ca.children.length > 1 : false;
                        };

                        // Paginate block children inside an editable box automatically across A4 pages
                        const paginateEditableBox = (startBox, editorType, startSheet) => {
                            let curSheet = startSheet;
                            let curBox = startBox;
                            const boxBottomPadPx = 6;
                            let guard = 0;

                            while (curBox && curSheet && continuationContainer && nextPageNum <= MAX_PAGES && guard++ < MAX_PAGES) {
                                curBox.dataset.page = curSheet.dataset.page || '1';
                                if (!isExceedingMargin(curSheet, curBox, boxBottomPadPx)) {
                                    break;
                                }

                                const children = Array.from(curBox.children);
                                if (children.length === 0) break;

                                let overflowIdx = -1;
                                for (let i = 0; i < children.length; i++) {
                                    if (isExceedingMargin(curSheet, children[i], boxBottomPadPx)) {
                                        overflowIdx = i;
                                        break;
                                    }
                                }
                                if (overflowIdx === -1) break;

                                const overflowEl = children[overflowIdx];
                                const tag = overflowEl.tagName.toLowerCase();
                                let movedFromSplit = false;
                                let nodesForNextBox = [];

                                // 1. Split <ul> / <ol> across pages by <li>
                                if (tag === 'ul' || tag === 'ol') {
                                    const items = Array.from(overflowEl.children).filter(c => c.tagName === 'LI');
                                    let liOverflow = -1;
                                    for (let j = 0; j < items.length; j++) {
                                        if (isExceedingMargin(curSheet, items[j], boxBottomPadPx)) {
                                            liOverflow = j;
                                            break;
                                        }
                                    }
                                    if (liOverflow > 0) {
                                        const splitId = overflowEl.dataset.splitGroup || `list-${splitGroupSeq++}`;
                                        overflowEl.dataset.splitGroup = splitId;
                                        const contList = overflowEl.cloneNode(false);
                                        contList.dataset.splitGroup = splitId;
                                        if (tag === 'ol') {
                                            const baseStart = parseInt(overflowEl.getAttribute('start') || '1', 10) || 1;
                                            contList.setAttribute('start', String(baseStart + liOverflow));
                                        }
                                        for (let j = liOverflow; j < items.length; j++) {
                                            contList.appendChild(items[j]);
                                        }
                                        nodesForNextBox.push(contList);
                                        for (let k = overflowIdx + 1; k < children.length; k++) {
                                            nodesForNextBox.push(children[k]);
                                        }
                                        movedFromSplit = true;
                                    }
                                }

                                // 2. Split <table> across pages by body <tr>, repeating <thead>
                                if (!movedFromSplit && tag === 'table') {
                                    const thead = overflowEl.querySelector('thead');
                                    const tbody = overflowEl.querySelector('tbody') || overflowEl;
                                    const bodyRows = Array.from(tbody.children).filter(c => c.tagName === 'TR');
                                    let rowOverflow = -1;
                                    for (let r = 0; r < bodyRows.length; r++) {
                                        if (isExceedingMargin(curSheet, bodyRows[r], boxBottomPadPx)) {
                                            rowOverflow = r;
                                            break;
                                        }
                                    }
                                    if (rowOverflow > 0) {
                                        const splitId = overflowEl.dataset.splitGroup || `tbl-${splitGroupSeq++}`;
                                        overflowEl.dataset.splitGroup = splitId;
                                        const contTable = overflowEl.cloneNode(false);
                                        contTable.dataset.splitGroup = splitId;
                                        if (thead) {
                                            const clonedHead = thead.cloneNode(true);
                                            clonedHead.dataset.clonedThead = 'true';
                                            clonedHead.classList.add('doc-split-table-thead');
                                            contTable.appendChild(clonedHead);
                                        }
                                        const contBody = document.createElement('tbody');
                                        for (let r = rowOverflow; r < bodyRows.length; r++) {
                                            contBody.appendChild(bodyRows[r]);
                                        }
                                        contTable.appendChild(contBody);
                                        nodesForNextBox.push(contTable);
                                        for (let k = overflowIdx + 1; k < children.length; k++) {
                                            nodesForNextBox.push(children[k]);
                                        }
                                        movedFromSplit = true;
                                    }
                                }

                                // 3. Split single long <p> / <div> crossing margin
                                if (!movedFromSplit && (tag === 'p' || tag === 'div')) {
                                    const contPara = splitLongParagraphAtMargin(curSheet, overflowEl, boxBottomPadPx);
                                    if (contPara) {
                                        nodesForNextBox.push(contPara);
                                        for (let k = overflowIdx + 1; k < children.length; k++) {
                                            nodesForNextBox.push(children[k]);
                                        }
                                        movedFromSplit = true;
                                    }
                                }

                                // 4. Move whole overflowing block + siblings (only stop if already sole block on a fresh continuation sheet)
                                if (!movedFromSplit) {
                                    const isFreshContBox = curBox.dataset.continuation === 'true' && !sheetHasPriorContent(curSheet);
                                    if (overflowIdx === 0 && isFreshContBox) {
                                        break;
                                    }
                                    for (let k = overflowIdx; k < children.length; k++) {
                                        nodesForNextBox.push(children[k]);
                                    }
                                }

                                if (nodesForNextBox.length === 0) break;

                                const newSheet = addNewSheet();
                                if (!newSheet) break;
                                const newBox = createContEditableBox(editorType, nextPageNum - 1);
                                nodesForNextBox.forEach(n => newBox.appendChild(n));
                                appendToSheet(newSheet, newBox);

                                curSheet = newSheet;
                                curBox = newBox;
                            }

                            return curSheet;
                        };

                        // 2. Paginate Seksi I.A (Notulensi)
                        if (notulensiBox && showNotulensi) {
                            paginateEditableBox(notulensiBox, 'notulensi', sheet1);
                        }

                        // 3. Flow & Paginate Seksi I.B (Kesimpulan & RTL) immediately after last Notulensi sheet
                        if (s1KWrap && showKesimpulan && continuationContainer) {
                            const activeSheetAfterNotulensi = getLastSheet();
                            if (activeSheetAfterNotulensi === sheet1) {
                                if (s1Container && s1KWrap.parentNode !== s1Container) {
                                    s1Container.appendChild(s1KWrap);
                                }
                            } else {
                                appendToSheet(activeSheetAfterNotulensi, s1KWrap);
                            }

                            let kesimpulanStartSheet = activeSheetAfterNotulensi;
                            const availableSpacePx = getMaxContentBottom(kesimpulanStartSheet) - getTopInSheet(kesimpulanStartSheet, s1KWrap);
                            const minStartSpacePx = 68;

                            if ((showNotulensi || kesimpulanStartSheet !== sheet1) && availableSpacePx < minStartSpacePx) {
                                if (s1KWrap.parentNode) s1KWrap.parentNode.removeChild(s1KWrap);
                                const kSheet = addNewSheet();
                                if (kSheet) {
                                    appendToSheet(kSheet, s1KWrap);
                                    kesimpulanStartSheet = kSheet;
                                }
                            }

                            if (kesimpulanBox) {
                                paginateEditableBox(kesimpulanBox, 'kesimpulan', kesimpulanStartSheet);
                            }
                        }

                        // 4. Flow Signature Block (#sheet-pengesahan-final) cleanly (NO AI-slop standalone header)
                        if (sigWrapper) {
                            const targetSheet = getLastSheet();
                            appendToSheet(targetSheet, sigWrapper);

                            if (isExceedingMargin(targetSheet, sigWrapper) && sheetHasPriorContent(targetSheet) && continuationContainer) {
                                if (sigWrapper.parentNode) sigWrapper.parentNode.removeChild(sigWrapper);
                                const sigSheet = addNewSheet();
                                if (sigSheet) appendToSheet(sigSheet, sigWrapper);
                            }
                        }

                        // 5. Flow Section II (#sheet-seksi-2-wrapper: Daftar Kehadiran Peserta) ALWAYS on dedicated annex sheet(s)
                        if (seksi2Wrapper) {
                            if (seksi2Wrapper.style.display !== 'none' && continuationContainer) {
                                const s2Sheet = addNewSheet();
                                if (s2Sheet) {
                                    appendToSheet(s2Sheet, seksi2Wrapper);

                                    // Auto-split long attendance tables across additional sheets repeating <thead>
                                    const attTable = document.getElementById('sheet-attendance-table');
                                    const attHead = attTable?.querySelector('thead');
                                    const attColgroup = attTable?.querySelector('colgroup');
                                    const attBody = attTable?.querySelector('tbody');

                                    let curAttSheet = s2Sheet;
                                    let guardAtt = 0;
                                    while (attTable && attBody && isExceedingMargin(curAttSheet, attTable, 4) && guardAtt++ < 25) {
                                        const rows = Array.from(attBody.children).filter(r => r.tagName === 'TR');
                                        if (rows.length <= 1) break;
                                        let splitRowIdx = -1;
                                        for (let r = 0; r < rows.length; r++) {
                                            if (isExceedingMargin(curAttSheet, rows[r], 4)) {
                                                splitRowIdx = r;
                                                break;
                                            }
                                        }
                                        if (splitRowIdx <= 0) break;

                                        const contSheet = addNewSheet();
                                        if (!contSheet) break;

                                        const contTable = attTable.cloneNode(false);
                                        contTable.removeAttribute('id');
                                        contTable.classList.add('office-attendance-cont-table');
                                        if (attColgroup) contTable.appendChild(attColgroup.cloneNode(true));
                                        if (attHead) contTable.appendChild(attHead.cloneNode(true));
                                        const contBody = document.createElement('tbody');
                                        for (let r = splitRowIdx; r < rows.length; r++) {
                                            contBody.appendChild(rows[r]);
                                        }
                                        contTable.appendChild(contBody);
                                        appendToSheet(contSheet, contTable);

                                        curAttSheet = contSheet;
                                    }
                                }
                            } else {
                                appendToSheet(getLastSheet(), seksi2Wrapper);
                            }
                        }

                        // 6. Flow Documentation Annex (#sheet-documentation-annex) on dedicated annex sheet(s)
                        if (docAnnex) {
                            if (docAnnex.style.display !== 'none' && continuationContainer) {
                                const annexSheet = addNewSheet();
                                if (annexSheet) {
                                    appendToSheet(annexSheet, docAnnex);

                                    let curDocSheet = annexSheet;
                                    let curDocTable = docAnnex.querySelector('table');
                                    let curDocBody = docAnnex.querySelector('#sheet-documentation-tbody');
                                    let guardDoc = 0;

                                    while (curDocTable && curDocBody && isExceedingMargin(curDocSheet, curDocTable, 4) && guardDoc++ < 25) {
                                        const rows = Array.from(curDocBody.children).filter(r => r.tagName === 'TR');
                                        if (rows.length <= 1) break;

                                        let splitRowIdx = -1;
                                        for (let r = 0; r < rows.length; r++) {
                                            if (isExceedingMargin(curDocSheet, rows[r], 4)) {
                                                splitRowIdx = r;
                                                break;
                                            }
                                        }
                                        if (splitRowIdx <= 0) break;

                                        const contSheet = addNewSheet();
                                        if (!contSheet) break;

                                        const contTable = curDocTable.cloneNode(false);
                                        contTable.classList.add('office-doc-cont-table');
                                        const contBody = document.createElement('tbody');
                                        for (let r = splitRowIdx; r < rows.length; r++) {
                                            contBody.appendChild(rows[r]);
                                        }
                                        contTable.appendChild(contBody);
                                        appendToSheet(contSheet, contTable);

                                        curDocSheet = contSheet;
                                        curDocTable = contTable;
                                        curDocBody = contBody;
                                    }
                                }
                            } else {
                                appendToSheet(getLastSheet(), docAnnex);
                            }
                        }

                        // 7. Update all sheets page numbering (strictly NO is-sheet-overflow stretching!)
                        const allSheets = workstation.querySelectorAll('.office-paper-sheet');
                        const totPages = allSheets.length;
                        allSheets.forEach((sh, idx) => {
                            const pNum = idx + 1;
                            sh.dataset.page = String(pNum);
                            sh.classList.remove('is-sheet-overflow');
                            const rh = sh.querySelector('.doc-running-header .doc-page-number');
                            if (rh) rh.textContent = `Halaman ${pNum} dari ${totPages}`;
                            const rf = sh.querySelector('.doc-running-footer .doc-page-number');
                            if (rf) rf.textContent = `Halaman ${pNum} dari ${totPages}`;
                        });

                        // 8. Single clean separator between Page 1 and Page 2
                        if (separator1) {
                            if (totPages <= 1) {
                                separator1.style.display = 'none';
                            } else {
                                separator1.style.display = 'block';
                                const indText = separator1.querySelector('.gap-indicator-text');
                                if (indText) indText.textContent = 'Pemisah Halaman • Menuju Halaman 2';
                            }
                        }

                        // 9. Re-bind editable boxes & images
                        workstation.querySelectorAll('.office-editable-box').forEach(b => attachBoxEvents(b));
                        if (savedSelectedImgSrc) {
                            const reselected = workstation.querySelector(`.office-editable-box img[src="${CSS.escape(savedSelectedImgSrc)}"]`);
                            if (reselected) selectImageElement(reselected);
                        }

                        if (hadCaretBookmark) {
                            restoreCaretBookmark();
                        }

                        syncContent(false);
                        updateZoomCompensation();
                        if (statusPageEl) handleScroll();
                    } finally {
                        cleanupCaretBookmarks();
                        this.isReflowing = false;
                    }
                }
            };

            // Image Upload Helper (Never stores base64 in DOM/DB — uploads to server)
            const imageInput = ribbon?.querySelector('#word-inline-image-input');
            const imageStatusEl = ribbon?.querySelector('#word-image-upload-status');

            const uploadInlineImage = async (file) => {
                if (!file || !imageUploadUrl) return;
                const allowedTypes = ['image/jpeg', 'image/png', 'image/webp'];
                if (!allowedTypes.includes(file.type)) {
                    if (typeof window.showToast === 'function') {
                        window.showToast('Format gambar tidak didukung. Gunakan JPEG, PNG, atau WebP.', 'error');
                    }
                    return;
                }
                if (file.size > 2 * 1024 * 1024) {
                    if (typeof window.showToast === 'function') {
                        window.showToast('Ukuran gambar maksimal 2 MB.', 'error');
                    }
                    return;
                }

                if (imageStatusEl) imageStatusEl.classList.remove('hidden');

                try {
                    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content
                        || form?.querySelector('input[name="_token"]')?.value
                        || '';
                    const fd = new FormData();
                    fd.append('image', file);

                    const res = await fetch(imageUploadUrl, {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                            'X-CSRF-TOKEN': csrfToken,
                        },
                        body: fd,
                    });
                    const payload = await res.json().catch(() => ({}));
                    if (!res.ok || !payload.data?.url) {
                        const errMsg = payload.errors?.image?.[0] || payload.message || 'Gagal mengunggah gambar notulensi.';
                        throw new Error(errMsg);
                    }

                    const box = activeBox && workstation.contains(activeBox) ? activeBox : notulensiBox;
                    if (!box) return;
                    box.focus();
                    if (savedRange && box.contains(savedRange.commonAncestorContainer)) {
                        const sel = window.getSelection();
                        sel.removeAllRanges();
                        sel.addRange(savedRange);
                    } else {
                        const range = document.createRange();
                        range.selectNodeContents(box);
                        range.collapse(false);
                        const sel = window.getSelection();
                        sel.removeAllRanges();
                        sel.addRange(range);
                    }

                    const safeUrl = escapeOfficeHtml(payload.data.url);
                    const safeAlt = escapeOfficeHtml(payload.data.alt || 'Gambar Notulensi');
                    const imgHtml = `<p style="text-align: center;"><img src="${safeUrl}" alt="${safeAlt}" style="width: 65%; max-width: 100%; height: auto; display: block; margin: 6pt auto;"></p><p><br></p>`;
                    document.execCommand('insertHTML', false, imgHtml);

                    const insertedImg = Array.from(box.querySelectorAll('img')).reverse().find(i => i.getAttribute('src') === payload.data.url);
                    if (insertedImg) {
                        insertedImg.addEventListener('load', () => paginationEngine.reflow(), { once: true });
                        selectImageElement(insertedImg);
                    }

                    syncContent(true);
                    paginationEngine.reflow();
                } catch (err) {
                    if (typeof window.showToast === 'function') {
                        window.showToast(err instanceof Error ? err.message : 'Gagal menyisipkan gambar.', 'error');
                    }
                } finally {
                    if (imageStatusEl) imageStatusEl.classList.add('hidden');
                    if (imageInput) imageInput.value = '';
                }
            };

            const attachBoxEvents = (box) => {
                if (!box || box.dataset.eventsBound === 'true') return;
                box.dataset.eventsBound = 'true';

                const editorType = box.dataset.editor;
                const hiddenInput = editorType === 'kesimpulan' ? kesimpulanHidden : notulensiHidden;

                box.addEventListener('focus', () => setActiveEditor(box, hiddenInput));
                box.addEventListener('click', (e) => {
                    setActiveEditor(box, hiddenInput);
                    const clickedImg = e.target?.closest ? e.target.closest('img') : null;
                    if (clickedImg && box.contains(clickedImg)) {
                        selectImageElement(clickedImg);
                    } else {
                        clearImageSelection();
                    }
                });
                box.addEventListener('keyup', updateActiveStates);
                box.addEventListener('mouseup', updateActiveStates);

                box.querySelectorAll('img').forEach((img) => {
                    if (!img.complete) {
                        img.addEventListener('load', () => debouncedReflow(80), { once: true });
                    }
                });

                box.addEventListener('keydown', (e) => {
                    if ((e.key === 'Backspace' || e.key === 'Delete') && selectedImageEl && box.contains(selectedImageEl)) {
                        e.preventDefault();
                        const parentP = selectedImageEl.closest('p, div');
                        selectedImageEl.remove();
                        if (parentP && parentP !== box && parentP.textContent.trim() === '' && !parentP.querySelector('img')) {
                            parentP.remove();
                        }
                        clearImageSelection();
                        syncContent(true);
                        paginationEngine.reflow();
                        return;
                    }

                    // Cross-page Backspace merge when cursor sits at offset 0 of a continuation box
                    if (e.key === 'Backspace' && box.dataset.continuation === 'true') {
                        const sel = window.getSelection();
                        if (sel && sel.rangeCount > 0 && sel.isCollapsed) {
                            const r = sel.getRangeAt(0);
                            const pre = r.cloneRange();
                            pre.selectNodeContents(box);
                            pre.setEnd(r.startContainer, r.startOffset);
                            if (pre.toString().length === 0) {
                                const boxes = Array.from(workstation.querySelectorAll(`[data-editor="${editorType}"]`));
                                const curIdx = boxes.indexOf(box);
                                if (curIdx > 0 && box.firstChild) {
                                    e.preventDefault();
                                    const prevBox = boxes[curIdx - 1];
                                    const lastInPrev = prevBox.lastElementChild;
                                    const firstInCur = box.firstElementChild;
                                    if (lastInPrev && firstInCur && lastInPrev.textContent.trim() === '' && !lastInPrev.querySelector('img')) {
                                        lastInPrev.remove();
                                    } else if (lastInPrev && firstInCur) {
                                        const range = document.createRange();
                                        range.selectNodeContents(lastInPrev);
                                        range.collapse(false);
                                        sel.removeAllRanges();
                                        sel.addRange(range);
                                    }
                                    prevBox.focus();
                                    setActiveEditor(prevBox, hiddenInput);
                                    syncContent(true);
                                    debouncedReflow(80);
                                    return;
                                }
                            }
                        }
                    }

                    if (e.key === 'Tab') {
                        e.preventDefault();
                        document.execCommand(e.shiftKey ? 'outdent' : 'indent', false, null);
                        syncContent(true);
                        updateActiveStates();
                        debouncedReflow(220);
                        return;
                    }

                    if (e.ctrlKey || e.metaKey) {
                        const key = e.key.toLowerCase();
                        const shortcutMap = {
                            b: 'bold',
                            i: 'italic',
                            u: 'underline',
                            l: 'justifyLeft',
                            e: 'justifyCenter',
                            r: 'justifyRight',
                            j: 'justifyFull',
                        };
                        if (shortcutMap[key]) {
                            e.preventDefault();
                            document.execCommand(shortcutMap[key], false, null);
                            syncContent(true);
                            updateActiveStates();
                            debouncedReflow(220);
                        } else if (key === 'z' || key === 'y') {
                            setTimeout(() => {
                                syncContent(true);
                                updateActiveStates();
                                debouncedReflow(220);
                            }, 15);
                        }
                    }
                });

                box.addEventListener('input', () => {
                    if (isHandlingPaste) return;
                    syncContent(true);
                    debouncedReflow(240);
                });

                box.addEventListener('blur', () => {
                    syncContent(false);
                });

                box.addEventListener('dragover', (e) => {
                    if (e.dataTransfer && Array.from(e.dataTransfer.types || []).includes('Files')) {
                        e.preventDefault();
                    }
                });

                box.addEventListener('drop', (e) => {
                    const droppedFiles = e.dataTransfer?.files;
                    if (droppedFiles && droppedFiles.length > 0) {
                        const imgFile = Array.from(droppedFiles).find(f => /^image\/(jpeg|png|webp)$/i.test(f.type));
                        if (imgFile) {
                            e.preventDefault();
                            setActiveEditor(box, hiddenInput);
                            void uploadInlineImage(imgFile);
                        }
                    }
                });

                // Clean Paste Sanitizer (Intercepts pasted screenshots -> server upload, never inline base64!)
                box.addEventListener('paste', (e) => {
                    const clipboardData = e.clipboardData || window.clipboardData;
                    if (clipboardData && clipboardData.items) {
                        const imageItem = Array.from(clipboardData.items).find(item => item.kind === 'file' && /^image\//i.test(item.type));
                        if (imageItem) {
                            const file = imageItem.getAsFile();
                            if (file) {
                                e.preventDefault();
                                setActiveEditor(box, hiddenInput);
                                const sel = window.getSelection();
                                if (sel && sel.rangeCount > 0) savedRange = sel.getRangeAt(0);
                                void uploadInlineImage(file);
                                return;
                            }
                        }
                    }

                    e.preventDefault();
                    clearTimeout(reflowTimer);
                    const htmlData = clipboardData ? clipboardData.getData('text/html') : '';
                    const textData = clipboardData ? clipboardData.getData('text/plain') : '';

                    isHandlingPaste = true;
                    try {
                        if (htmlData) {
                            try {
                                const parser = new DOMParser();
                                const doc = parser.parseFromString(htmlData, 'text/html');
                                doc.querySelectorAll('script, style, meta, link, object, embed, iframe').forEach(el => el.remove());

                                // Strip inter-block newline formatting whitespace that skews text/caret offsets
                                Array.from(doc.body.querySelectorAll('body, div, ul, ol, table, thead, tbody, tr')).concat([doc.body]).forEach(container => {
                                    Array.from(container.childNodes).forEach(cn => {
                                        if (cn.nodeType === Node.TEXT_NODE && /^\s+$/.test(cn.nodeValue || '') && (cn.nodeValue || '').includes('\n')) {
                                            cn.remove();
                                        }
                                    });
                                });

                                const allowedTags = [
                                    'p', 'br', 'b', 'strong', 'i', 'em', 'u', 's', 'strike',
                                    'h2', 'h3', 'h4', 'ul', 'ol', 'li', 'blockquote', 'hr',
                                    'a', 'img', 'font', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'sup', 'sub'
                                ];

                                Array.from(doc.body.querySelectorAll('*')).forEach(el => {
                                    const tag = el.tagName.toLowerCase();
                                    if (!allowedTags.includes(tag)) {
                                        el.replaceWith(...el.childNodes);
                                        return;
                                    }
                                    if (tag === 'img') {
                                        const src = el.getAttribute('src') || '';
                                        if (!/^\/storage\/agendas\/\d+\/notulen_images\/[A-Za-z0-9_-]+\.(?:jpe?g|png|webp)$/i.test(src)) {
                                            el.remove();
                                            return;
                                        }
                                    }
                                    Array.from(el.attributes).forEach(attr => {
                                        const attrName = attr.name.toLowerCase();
                                        if (tag === 'img' && ['src', 'alt', 'width', 'height', 'style'].includes(attrName)) return;
                                        if ((tag === 'td' || tag === 'th') && ['colspan', 'rowspan'].includes(attrName)) return;
                                        if (tag === 'a' && attrName === 'href') {
                                            const hrefVal = attr.value.trim();
                                            if (/^https?:\/\//i.test(hrefVal)) {
                                                el.setAttribute('href', hrefVal);
                                                el.setAttribute('rel', 'noopener noreferrer');
                                                return;
                                            }
                                        }
                                        if (tag === 'font') {
                                            if (attrName === 'color' && (/^#[0-9a-f]{3,6}$/i.test(attr.value.trim()) || /^[a-z]+$/i.test(attr.value.trim()))) return;
                                            if (attrName === 'size' && /^[1-7]$/.test(attr.value.trim())) return;
                                        }
                                        if (attrName === 'style') {
                                            const alignMatch = attr.value.match(/text-align\s*:\s*(left|center|right|justify)/i);
                                            if (alignMatch) {
                                                el.setAttribute('style', `text-align: ${alignMatch[1].toLowerCase()};`);
                                                return;
                                            }
                                        }
                                        el.removeAttribute(attr.name);
                                    });
                                });

                                const cleanHtml = doc.body.innerHTML.trim();
                                if (cleanHtml) {
                                    document.execCommand('insertHTML', false, cleanHtml);
                                } else {
                                    document.execCommand('insertText', false, textData);
                                }
                            } catch (err) {
                                document.execCommand('insertText', false, textData);
                            }
                        } else if (textData) {
                            const paragraphs = textData
                                .split(/\r?\n\r?\n/)
                                .map(p => p.trim())
                                .filter(Boolean)
                                .map(p => `<p>${escapeOfficeHtml(p).replace(/\r?\n/g, '<br>')}</p>`)
                                .join('');

                            if (paragraphs) {
                                document.execCommand('insertHTML', false, paragraphs);
                            } else {
                                document.execCommand('insertText', false, textData);
                            }
                        }

                        syncContent(true);
                        updateActiveStates();
                        paginationEngine.reflow();
                    } finally {
                        isHandlingPaste = false;
                    }
                });
            };

            window.addEventListener('office:reflow', () => {
                paginationEngine.reflow();
            }, { signal: pageAc.signal });

            setActiveEditor(notulensiBox, notulensiHidden);
            workstation.querySelectorAll('.office-editable-box').forEach(b => attachBoxEvents(b));
            setPaperSize();
            paginationEngine.reflow();

            // Deselect inline image when clicking outside editor/context group
            document.addEventListener('click', (e) => {
                if (!selectedImageEl) return;
                const imgCtx = ribbon?.querySelector('#word-image-context-group');
                if (e.target === selectedImageEl) return;
                if (imgCtx && imgCtx.contains(e.target)) return;
                clearImageSelection();
            }, { signal: pageAc.signal });

            // 3. Ribbon Toolbar Commands
            if (ribbon) {
                const formatSelect = ribbon.querySelector('select[data-command="formatBlock"]');
                const fontSizeSelect = ribbon.querySelector('select[data-action="fontSize"]');
                const tablePicker = ribbon.querySelector('.word-table-picker');

                const saveSelection = () => {
                    const sel = window.getSelection();
                    if (sel && sel.rangeCount > 0) savedRange = sel.getRangeAt(0);
                };

                const restoreSelection = () => {
                    if (activeBox) activeBox.focus();
                    if (savedRange) {
                        const sel = window.getSelection();
                        sel.removeAllRanges();
                        sel.addRange(savedRange);
                    }
                };

                ribbon.querySelectorAll('.word-btn').forEach(btn => {
                    btn.addEventListener('mousedown', (e) => {
                        e.preventDefault();
                        saveSelection();
                    });
                });
                ribbon.querySelectorAll('select.word-select').forEach(sel => {
                    sel.addEventListener('mousedown', saveSelection);
                    sel.addEventListener('focus', saveSelection);
                });

                ribbon.querySelectorAll('button[data-command]').forEach(btn => {
                    btn.addEventListener('click', (e) => {
                        e.preventDefault();
                        restoreSelection();
                        const cmd = btn.dataset.command;
                        if (cmd === 'blockquote') {
                            document.execCommand('formatBlock', false, 'blockquote');
                        } else if (cmd === 'insertHorizontalRule') {
                            document.execCommand('insertHorizontalRule', false, null);
                        } else {
                            document.execCommand(cmd, false, null);
                        }
                        syncContent(true);
                        updateActiveStates();
                        debouncedReflow(200);
                    });
                });

                if (formatSelect) {
                    formatSelect.addEventListener('change', (e) => {
                        restoreSelection();
                        const val = e.target.value;
                        if (val) {
                            document.execCommand('formatBlock', false, val);
                            syncContent(true);
                            updateActiveStates();
                            debouncedReflow(200);
                        }
                    });
                }

                if (fontSizeSelect) {
                    fontSizeSelect.addEventListener('change', (e) => {
                        restoreSelection();
                        const val = e.target.value;
                        if (val) {
                            document.execCommand('fontSize', false, val);
                            syncContent(true);
                            updateActiveStates();
                            debouncedReflow(200);
                        }
                    });
                }

                // Inline Image Insert & Contextual Controls
                const insertImageBtn = ribbon.querySelector('button[data-action="insertImage"]');
                if (insertImageBtn && imageInput) {
                    insertImageBtn.addEventListener('click', (e) => {
                        e.preventDefault();
                        saveSelection();
                        imageInput.click();
                    });
                    imageInput.addEventListener('change', () => {
                        const file = imageInput.files?.[0];
                        if (file) {
                            void uploadInlineImage(file);
                        }
                    });
                }

                ribbon.querySelectorAll('button[data-action="imgSize"]').forEach(btn => {
                    btn.addEventListener('click', (e) => {
                        e.preventDefault();
                        if (!selectedImageEl) return;
                        const size = btn.dataset.size || '65%';
                        selectedImageEl.style.width = size;
                        selectedImageEl.style.maxWidth = '100%';
                        selectedImageEl.style.height = 'auto';
                        ribbon.querySelectorAll('button[data-action="imgSize"]').forEach(b => b.classList.toggle('is-active', b === btn));
                        syncContent(true);
                        paginationEngine.reflow();
                    });
                });

                ribbon.querySelectorAll('button[data-action="imgAlign"]').forEach(btn => {
                    btn.addEventListener('click', (e) => {
                        e.preventDefault();
                        if (!selectedImageEl) return;
                        const align = btn.dataset.align || 'center';
                        selectedImageEl.style.display = 'block';
                        if (align === 'left') {
                            selectedImageEl.style.margin = '6pt auto 6pt 0';
                        } else if (align === 'right') {
                            selectedImageEl.style.margin = '6pt 0 6pt auto';
                        } else {
                            selectedImageEl.style.margin = '6pt auto';
                        }
                        const parentBlock = selectedImageEl.closest('p, div');
                        if (parentBlock && parentBlock.classList && !parentBlock.classList.contains('office-editable-box')) {
                            parentBlock.style.textAlign = align;
                        }
                        syncContent(true);
                        paginationEngine.reflow();
                    });
                });

                const imgRemoveBtn = ribbon.querySelector('button[data-action="imgRemove"]');
                if (imgRemoveBtn) {
                    imgRemoveBtn.addEventListener('click', (e) => {
                        e.preventDefault();
                        if (!selectedImageEl) return;
                        const parentP = selectedImageEl.closest('p, div');
                        selectedImageEl.remove();
                        if (parentP && !parentP.classList.contains('office-editable-box') && parentP.textContent.trim() === '' && !parentP.querySelector('img')) {
                            parentP.remove();
                        }
                        clearImageSelection();
                        syncContent(true);
                        paginationEngine.reflow();
                    });
                }

                // Link Popover
                const linkBtn = ribbon.querySelector('button[data-action="insertLink"]');
                const linkPopover = ribbon.querySelector('#word-link-popover');
                const linkUrlInput = ribbon.querySelector('#word-link-url-input');
                const linkErrorEl = ribbon.querySelector('#word-link-error');
                const linkApplyBtn = ribbon.querySelector('#word-link-apply-btn');
                const linkUnlinkBtn = ribbon.querySelector('#word-link-unlink-btn');
                const linkCancelBtn = ribbon.querySelector('#word-link-cancel-btn');

                if (linkBtn && linkPopover && linkUrlInput) {
                    const closeLinkPopover = () => {
                        linkPopover.classList.add('hidden');
                        if (linkErrorEl) linkErrorEl.classList.add('hidden');
                    };
                    linkBtn.addEventListener('click', (e) => {
                        e.preventDefault();
                        e.stopPropagation();
                        saveSelection();
                        const selEl = getSelectionElement();
                        const existingLink = selEl && activeBox && activeBox.contains(selEl) ? selEl.closest('a[href]') : null;
                        linkUrlInput.value = existingLink ? existingLink.getAttribute('href') || '' : '';
                        if (linkErrorEl) linkErrorEl.classList.add('hidden');
                        linkPopover.classList.toggle('hidden');
                        if (!linkPopover.classList.contains('hidden')) setTimeout(() => linkUrlInput.focus(), 20);
                    });
                    linkApplyBtn?.addEventListener('click', (e) => {
                        e.preventDefault();
                        const rawUrl = linkUrlInput.value.trim();
                        if (!/^https?:\/\//i.test(rawUrl)) {
                            if (linkErrorEl) linkErrorEl.classList.remove('hidden');
                            linkUrlInput.focus();
                            return;
                        }
                        closeLinkPopover();
                        restoreSelection();
                        const sel = window.getSelection();
                        if (sel && sel.isCollapsed) {
                            const safeHref = escapeOfficeHtml(rawUrl);
                            document.execCommand('insertHTML', false, `<a href="${safeHref}" rel="noopener noreferrer">${safeHref}</a>`);
                        } else {
                            document.execCommand('createLink', false, rawUrl);
                        }
                        syncContent(true);
                        updateActiveStates();
                        debouncedReflow(200);
                    });
                    linkUnlinkBtn?.addEventListener('click', (e) => {
                        e.preventDefault();
                        closeLinkPopover();
                        restoreSelection();
                        document.execCommand('unlink', false, null);
                        syncContent(true);
                        updateActiveStates();
                        debouncedReflow(200);
                    });
                    linkCancelBtn?.addEventListener('click', (e) => {
                        e.preventDefault();
                        closeLinkPopover();
                    });
                    document.addEventListener('click', (e) => {
                        if (!linkPopover.contains(e.target) && e.target !== linkBtn && !linkBtn.contains(e.target)) {
                            closeLinkPopover();
                        }
                    }, { signal: pageAc.signal });
                }

                // Quick Structure Template
                const templateBtn = ribbon.querySelector('button[data-action="insertTemplate"]');
                if (templateBtn) {
                    templateBtn.addEventListener('click', (e) => {
                        e.preventDefault();
                        restoreSelection();
                        if (!activeBox) return;
                        const templateHtml = `<h3>I. Pokok Pembahasan</h3><ul><li>...</li></ul><h3>II. Arahan Pimpinan</h3><p>...</p><h3>III. Rencana Tindak Lanjut (RTL)</h3><table style="width: 100%; border-collapse: collapse;" border="1"><thead><tr><th style="border: 0.75pt solid #000000; padding: 4pt 6pt;">No</th><th style="border: 0.75pt solid #000000; padding: 4pt 6pt;">Uraian Tindak Lanjut</th><th style="border: 0.75pt solid #000000; padding: 4pt 6pt;">Penanggung Jawab</th><th style="border: 0.75pt solid #000000; padding: 4pt 6pt;">Batas Waktu</th></tr></thead><tbody><tr><td style="border: 0.75pt solid #000000; padding: 4pt 6pt;">1</td><td style="border: 0.75pt solid #000000; padding: 4pt 6pt;">&nbsp;</td><td style="border: 0.75pt solid #000000; padding: 4pt 6pt;">&nbsp;</td><td style="border: 0.75pt solid #000000; padding: 4pt 6pt;">&nbsp;</td></tr></tbody></table><p><br></p>`;
                        document.execCommand('insertHTML', false, templateHtml);
                        syncContent(true);
                        updateActiveStates();
                        paginationEngine.reflow();
                    });
                }

                // Contextual Table Row & Column Manipulation
                const handleTableAction = (action) => {
                    restoreSelection();
                    const cell = getActiveTableCell();
                    if (!cell) return;
                    const row = cell.closest('tr');
                    const table = cell.closest('table');
                    if (!row || !table) return;
                    const colIdx = Array.from(row.children).indexOf(cell);

                    if (action === 'tableAddRow') {
                        const newRow = document.createElement('tr');
                        for (let i = 0; i < row.children.length; i++) {
                            const td = document.createElement('td');
                            td.setAttribute('style', 'border: 0.75pt solid #000000; padding: 4pt 6pt;');
                            td.innerHTML = '&nbsp;';
                            newRow.appendChild(td);
                        }
                        if (row.parentElement?.tagName.toLowerCase() === 'thead') {
                            const tbody = table.querySelector('tbody') || table;
                            tbody.insertBefore(newRow, tbody.firstChild);
                        } else {
                            row.parentElement.insertBefore(newRow, row.nextSibling);
                        }
                    } else if (action === 'tableRemoveRow') {
                        if (table.querySelectorAll('tr').length <= 1) table.remove();
                        else row.remove();
                    } else if (action === 'tableAddCol') {
                        table.querySelectorAll('tr').forEach(tr => {
                            const isHeader = tr.parentElement?.tagName.toLowerCase() === 'thead';
                            const newCell = document.createElement(isHeader ? 'th' : 'td');
                            newCell.setAttribute('style', 'border: 0.75pt solid #000000; padding: 4pt 6pt;');
                            newCell.innerHTML = isHeader ? 'Kolom' : '&nbsp;';
                            const ref = tr.children[colIdx] || null;
                            tr.insertBefore(newCell, ref ? ref.nextSibling : null);
                        });
                    } else if (action === 'tableRemoveCol') {
                        if (row.children.length <= 1) table.remove();
                        else {
                            table.querySelectorAll('tr').forEach(tr => {
                                if (tr.children[colIdx]) tr.children[colIdx].remove();
                            });
                        }
                    }
                    syncContent(true);
                    updateActiveStates();
                    paginationEngine.reflow();
                };

                ['tableAddRow', 'tableRemoveRow', 'tableAddCol', 'tableRemoveCol'].forEach(action => {
                    ribbon.querySelector(`button[data-action="${action}"]`)?.addEventListener('click', (e) => {
                        e.preventDefault();
                        handleTableAction(action);
                    });
                });

                // Color & Highlight Pickers
                ribbon.querySelectorAll('.word-color-btn').forEach(colorBtn => {
                    const action = colorBtn.dataset.action;
                    const colorInput = ribbon.querySelector(`input[data-color-for="${action}"]`);
                    const indicator = colorBtn.querySelector('.color-indicator');
                    if (colorInput) {
                        colorBtn.addEventListener('click', (e) => {
                            e.preventDefault();
                            saveSelection();
                            colorInput.click();
                        });
                        colorInput.addEventListener('input', (e) => {
                            const selectedColor = e.target.value;
                            if (indicator) indicator.style.background = selectedColor;
                            restoreSelection();
                            if (action === 'textColor') {
                                document.execCommand('foreColor', false, selectedColor);
                            } else if (action === 'highlight') {
                                try {
                                    if (!document.execCommand('hiliteColor', false, selectedColor)) {
                                        document.execCommand('backColor', false, selectedColor);
                                    }
                                } catch (err) {
                                    document.execCommand('backColor', false, selectedColor);
                                }
                            }
                            syncContent(true);
                        });
                    }
                });

                // Table Grid Picker
                const tableBtn = ribbon.querySelector('button[data-action="insertTable"]');
                if (tableBtn && tablePicker) {
                    const maxRows = 6;
                    const maxCols = 6;
                    let gridHtml = '<div class="word-table-grid">';
                    for (let r = 1; r <= maxRows; r++) {
                        for (let c = 1; c <= maxCols; c++) {
                            gridHtml += `<div class="word-table-cell" data-row="${r}" data-col="${c}"></div>`;
                        }
                    }
                    gridHtml += '</div><div class="word-table-picker-label">Pilih Ukuran (0 × 0)</div>';
                    tablePicker.innerHTML = gridHtml;

                    const cells = tablePicker.querySelectorAll('.word-table-cell');
                    const labelEl = tablePicker.querySelector('.word-table-picker-label');
                    const updateGridSelection = (targetRow, targetCol) => {
                        cells.forEach(cell => {
                            const r = parseInt(cell.dataset.row, 10);
                            const c = parseInt(cell.dataset.col, 10);
                            cell.classList.toggle('selected', r <= targetRow && c <= targetCol);
                        });
                        if (labelEl) {
                            labelEl.textContent = targetRow > 0 && targetCol > 0
                                ? `${targetRow} × ${targetCol} Tabel`
                                : 'Pilih Ukuran (0 × 0)';
                        }
                    };

                    cells.forEach(cell => {
                        cell.addEventListener('mouseenter', () => {
                            updateGridSelection(parseInt(cell.dataset.row, 10), parseInt(cell.dataset.col, 10));
                        });
                        cell.addEventListener('click', (e) => {
                            e.preventDefault();
                            e.stopPropagation();
                            const r = parseInt(cell.dataset.row, 10);
                            const c = parseInt(cell.dataset.col, 10);
                            let tableHtml = '<table style="width: 100%; border-collapse: collapse;" border="1"><thead><tr>';
                            for (let colIdx = 1; colIdx <= c; colIdx++) {
                                tableHtml += `<th style="border: 0.75pt solid #000000; padding: 4pt 6pt;">Kolom ${colIdx}</th>`;
                            }
                            tableHtml += '</tr></thead><tbody>';
                            for (let rowIdx = 1; rowIdx < r; rowIdx++) {
                                tableHtml += '<tr>';
                                for (let colIdx = 1; colIdx <= c; colIdx++) {
                                    tableHtml += '<td style="border: 0.75pt solid #000000; padding: 4pt 6pt;">&nbsp;</td>';
                                }
                                tableHtml += '</tr>';
                            }
                            tableHtml += '</tbody></table><p><br></p>';
                            tablePicker.classList.remove('open');
                            restoreSelection();
                            document.execCommand('insertHTML', false, tableHtml);
                            syncContent(true);
                            paginationEngine.reflow();
                        });
                    });

                    tablePicker.addEventListener('mouseleave', () => updateGridSelection(0, 0));
                    tableBtn.addEventListener('click', (e) => {
                        e.preventDefault();
                        e.stopPropagation();
                        saveSelection();
                        tablePicker.classList.toggle('open');
                        updateGridSelection(0, 0);
                    });
                    document.addEventListener('click', (e) => {
                        if (!tablePicker.contains(e.target) && e.target !== tableBtn) {
                            tablePicker.classList.remove('open');
                        }
                    }, { signal: pageAc.signal });
                }

                // Clear All Button
                const clearAllBtn = ribbon.querySelector('button[data-action="clearAll"]');
                if (clearAllBtn) {
                    clearAllBtn.addEventListener('click', (e) => {
                        e.preventDefault();
                        const targetType = activeBox?.dataset.editor || 'notulensi';
                        const primary = targetType === 'kesimpulan' ? kesimpulanBox : notulensiBox;
                        if (!primary) return;

                        const sectionLabel = targetType === 'kesimpulan'
                            ? 'Kesimpulan & Rencana Tindak Lanjut (RTL)'
                            : 'Catatan Jalannya Rapat (Notulensi)';

                        const executeClear = () => {
                            workstation.querySelectorAll(`[data-editor="${targetType}"]`).forEach((b, idx) => {
                                if (idx === 0) b.innerHTML = '';
                                else b.remove();
                            });
                            clearImageSelection();
                            syncContent(true);
                            updateActiveStates();
                            paginationEngine.reflow();
                            primary.focus();
                        };

                        if (typeof window.showModal === 'function') {
                            window.showModal({
                                title: 'Kosongkan Isi Bagian Ini?',
                                message: `Seluruh isi pada bagian "${sectionLabel}" akan dihapus dari editor. Anda masih dapat membatalkannya sebelum menyimpan ke server.`,
                                type: 'danger',
                                confirmText: 'Ya, Kosongkan',
                                cancelText: 'Batal',
                                onConfirm: executeClear,
                            });
                        } else if (confirm('Kosongkan teks pada bagian yang sedang aktif?')) {
                            executeClear();
                        }
                    });
                }
            }

            // Local Draft Recovery & AJAX Draft Save
            const localDraftBanner = workstation.querySelector('#office-local-draft-banner');
            const conflictBanner = workstation.querySelector('#office-conflict-banner');
            const conflictMsgEl = workstation.querySelector('#office-conflict-message');
            const btnRestoreLocalDraft = workstation.querySelector('#btn-restore-local-draft');
            const btnDiscardLocalDraft = workstation.querySelector('#btn-discard-local-draft');
            const btnSaveDraftAjax = workstation.querySelector('#btn-save-draft-ajax');
            const btnConflictReload = workstation.querySelector('#btn-conflict-reload');
            const btnConflictForceSave = workstation.querySelector('#btn-conflict-force-save');

            if (draftStorageKey && localDraftBanner) {
                try {
                    const rawBackup = localStorage.getItem(draftStorageKey);
                    if (rawBackup) {
                        const parsedBackup = JSON.parse(rawBackup);
                        const serverN = (notulensiHidden?.value || '').trim();
                        const serverK = (kesimpulanHidden?.value || '').trim();
                        if (parsedBackup && ((parsedBackup.notulensi || '').trim() !== serverN || (parsedBackup.kesimpulan || '').trim() !== serverK)) {
                            localDraftBanner.classList.remove('hidden');
                            btnRestoreLocalDraft?.addEventListener('click', () => {
                                reclaimEditorContinuations('notulensi', notulensiBox);
                                reclaimEditorContinuations('kesimpulan', kesimpulanBox);
                                if (notulensiBox) notulensiBox.innerHTML = parsedBackup.notulensi || '';
                                if (kesimpulanBox) kesimpulanBox.innerHTML = parsedBackup.kesimpulan || '';
                                localDraftBanner.classList.add('hidden');
                                syncContent(true);
                                updateActiveStates();
                                paginationEngine.reflow();
                            });
                            btnDiscardLocalDraft?.addEventListener('click', () => {
                                clearLocalDraftBackup();
                                localDraftBanner.classList.add('hidden');
                            });
                        } else {
                            clearLocalDraftBackup();
                        }
                    }
                } catch (e) {}
            }

            const saveDraftAjax = async (forceOverwrite = false) => {
                if (!form || !btnSaveDraftAjax) return;
                syncContent(false);
                const originalHtml = btnSaveDraftAjax.innerHTML;
                btnSaveDraftAjax.disabled = true;
                btnSaveDraftAjax.innerHTML = '<span>Menyimpan...</span>';

                try {
                    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content
                        || form.querySelector('input[name="_token"]')?.value
                        || '';
                    const headers = {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': csrfToken,
                        'X-Expected-Updated-At': workstation.dataset.updatedAt || '',
                    };
                    if (forceOverwrite) headers['X-Force-Overwrite'] = '1';

                    const res = await fetch(form.action, {
                        method: 'POST',
                        headers,
                        body: new FormData(form),
                    });
                    const payload = await res.json().catch(() => ({}));

                    if (res.status === 409) {
                        if (conflictBanner) conflictBanner.classList.remove('hidden');
                        if (conflictMsgEl && payload.message) conflictMsgEl.textContent = payload.message;
                        return;
                    }
                    if (!res.ok) throw new Error(payload.message || 'Gagal menyimpan draf notulensi.');

                    if (payload.updated_at) workstation.dataset.updatedAt = payload.updated_at;
                    if (conflictBanner) conflictBanner.classList.add('hidden');
                    if (localDraftBanner) localDraftBanner.classList.add('hidden');
                    clearLocalDraftBackup();

                    const now = new Date();
                    const hhmm = `${String(now.getHours()).padStart(2, '0')}:${String(now.getMinutes()).padStart(2, '0')}`;
                    updateSaveStateUI(false, hhmm);
                } catch (err) {
                    if (topSaveStatusEl) {
                        topSaveStatusEl.className = 'hidden sm:inline-flex items-center gap-1.5 text-[11px] font-semibold text-rose-700 px-2';
                        topSaveStatusEl.textContent = err instanceof Error ? err.message : 'Gagal menyimpan draf';
                    }
                } finally {
                    btnSaveDraftAjax.disabled = false;
                    btnSaveDraftAjax.innerHTML = originalHtml;
                }
            };

            btnSaveDraftAjax?.addEventListener('click', (e) => {
                e.preventDefault();
                void saveDraftAjax(false);
            });
            btnConflictForceSave?.addEventListener('click', (e) => {
                e.preventDefault();
                void saveDraftAjax(true);
            });
            btnConflictReload?.addEventListener('click', (e) => {
                e.preventDefault();
                isSubmittingForm = true;
                clearLocalDraftBackup();
                window.location.reload();
            });

            // 4. Keyboard Shortcut Ctrl+S / Cmd+S
            document.addEventListener('keydown', (e) => {
                if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
                    const saveForm = workstation.querySelector('#notulen-form') || workstation.querySelector('form');
                    if (saveForm) {
                        e.preventDefault();
                        isSubmittingForm = true;
                        clearLocalDraftBackup();
                        updateSaveStateUI(false);
                        syncContent(false);
                        saveForm.requestSubmit ? saveForm.requestSubmit() : saveForm.submit();
                    }
                }
            }, { signal: pageAc.signal });

            // 5. Beforeunload Guard
            window.addEventListener('beforeunload', (e) => {
                if (window.__officeDirtyState && !isSubmittingForm) {
                    e.preventDefault();
                    e.returnValue = '';
                }
            }, { signal: pageAc.signal });

            if (form) {
                form.addEventListener('submit', () => {
                    isSubmittingForm = true;
                    clearLocalDraftBackup();
                    updateSaveStateUI(false);
                    syncContent(false);
                });
            }
            workstation.querySelectorAll('button[form="notulen-form"]').forEach(btn => {
                btn.addEventListener('click', () => {
                    isSubmittingForm = true;
                    clearLocalDraftBackup();
                    updateSaveStateUI(false);
                    syncContent(false);
                });
            });

            window.addEventListener('load', () => paginationEngine.reflow(), { once: true, signal: pageAc.signal });
        }
    };

    window.NotulenWorkstationV2 = NotulenWorkstationV2;

    if (document.readyState !== 'loading') {
        NotulenWorkstationV2.init();
    } else {
        document.addEventListener('DOMContentLoaded', () => NotulenWorkstationV2.init(), { once: true });
    }
    window.addEventListener('page:loaded', () => NotulenWorkstationV2.init());
})();
