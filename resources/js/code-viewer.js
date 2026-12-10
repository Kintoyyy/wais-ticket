// Shows text and MikroTik configs with CodeMirror, read-only. Built into public/js by "npm run build:viewer".
import { EditorState } from '@codemirror/state';
import { Decoration, EditorView, highlightSpecialChars, keymap, lineNumbers, ViewPlugin } from '@codemirror/view';
import { bracketMatching, HighlightStyle, StreamLanguage, syntaxHighlighting } from '@codemirror/language';
import { highlightSelectionMatches, openSearchPanel, search, searchKeymap } from '@codemirror/search';
import { tags } from '@lezer/highlight';

const COMMANDS = new Set('add set remove enable disable print export import move find edit reset comment'.split(' '));

/** RouterOS scripts (.rsc), as exported by MikroTik devices. */
const routerOs = StreamLanguage.define({
    startState: () => ({ inString: false }),
    token(stream, state) {
        if (state.inString) {
            while (! stream.eol()) {
                const c = stream.next();
                if (c === '\\') stream.next();
                else if (c === '"') { state.inString = false; break; }
            }
            return 'string';
        }
        if (stream.eatSpace()) return null;
        if (stream.sol() && stream.match(/^\s*#.*/)) return 'comment';
        if (stream.sol() && stream.match(/^\/[a-z0-9-]+(?:[ /](?!add\b|set\b|remove\b|print\b)[a-z0-9-]+(?![\w-]*=))*/)) return 'heading';
        if (stream.match('"')) { state.inString = true; return 'string'; }
        if (stream.match(/^:[a-z]+/i)) return 'keyword';
        if (stream.match(/^\$[\w-]+/)) return 'variableName';
        if (stream.match(/^[\w.-]+(?==)/)) return 'propertyName';
        if (stream.match(/^\d+\.\d+\.\d+\.\d+(?:\/\d+)?/) || stream.match(/^(?:[\da-f]{2}:){5}[\da-f]{2}/i) || stream.match(/^\d+(?:[smhdwkMG]\b)?(?![\w-])/)) return 'number';
        if (stream.match(/^(?:yes|no|true|false|accept|drop|reject|masquerade)\b/)) return 'atom';
        if (stream.match(/^[\w.-]+/)) return COMMANDS.has(stream.current()) ? 'keyword' : null;
        stream.next();
        return null;
    },
    languageData: { commentTokens: { line: '#' } },
});

const colors = (dark) => syntaxHighlighting(HighlightStyle.define([
    { tag: tags.heading, color: dark ? '#5eead4' : '#0f766e', fontWeight: '600' },
    { tag: tags.keyword, color: dark ? '#c4b5fd' : '#6d28d9' },
    { tag: tags.propertyName, color: dark ? '#93c5fd' : '#1d4ed8' },
    { tag: tags.string, color: dark ? '#86efac' : '#15803d' },
    { tag: tags.number, color: dark ? '#fdba74' : '#b45309' },
    { tag: tags.atom, color: dark ? '#f9a8d4' : '#be185d' },
    { tag: tags.variableName, color: dark ? '#fde68a' : '#92400e' },
    { tag: tags.comment, color: dark ? '#a1a1aa' : '#64748b', fontStyle: 'italic' },
]));

const theme = (dark) => EditorView.theme({
    '&': { height: '100%', fontSize: '13px', backgroundColor: dark ? '#18181b' : '#fff', color: dark ? '#e4e4e7' : '#18181b' },
    '.cm-scroller': { fontFamily: 'ui-monospace, SFMono-Regular, Menlo, Consolas, monospace', lineHeight: '1.55' },
    '.cm-gutters': { backgroundColor: dark ? '#27272a' : '#f4f4f5', color: dark ? '#a1a1aa' : '#71717a', border: 'none' },
    '.cm-panels': { backgroundColor: dark ? '#27272a' : '#f4f4f5', color: 'inherit' },
    '.cm-added': { backgroundColor: dark ? 'rgb(22 163 74 / .25)' : '#dcfce7' },
    '.cm-removed': { backgroundColor: dark ? 'rgb(220 38 38 / .25)' : '#fee2e2' },
}, { dark });

/** Colors the added and removed lines of a config change. */
const diffLines = ViewPlugin.fromClass(class {
    constructor(view) { this.decorations = this.build(view); }
    update(update) { if (update.docChanged || update.viewportChanged) this.decorations = this.build(update.view); }
    build(view) {
        const marks = [];
        for (const { from, to } of view.visibleRanges) {
            for (let at = from; at <= to;) {
                const line = view.state.doc.lineAt(at);
                const name = { '+': 'cm-added', '-': 'cm-removed' }[line.text[0]];
                if (name) marks.push(Decoration.line({ class: name }).range(line.from));
                at = line.to + 1;
            }
        }
        return Decoration.set(marks);
    }
}, { decorations: (plugin) => plugin.decorations });

export function isRouterOs(name, text) {
    return /\.rsc$/i.test(name) || /^#.*\bRouterOS\b/m.test(text.slice(0, 500));
}

/** @returns {{search: () => void, zoom: (scale: number) => void, destroy: () => void}} */
export function show(parent, text, { name = '', diff = false } = {}) {
    const dark = document.documentElement.classList.contains('dark');
    const view = new EditorView({
        parent,
        state: EditorState.create({
            doc: text,
            extensions: [
                lineNumbers(), highlightSpecialChars(), EditorView.lineWrapping, bracketMatching(), highlightSelectionMatches(), search({ top: true }),
                EditorState.readOnly.of(true), EditorView.contentAttributes.of({ 'aria-label': name || 'File' }), keymap.of(searchKeymap),
                theme(dark), colors(dark),
                diff ? diffLines : [],
                ! diff && isRouterOs(name, text) ? routerOs : [],
            ],
        }),
    });

    return {
        search: () => openSearchPanel(view),
        // Bigger or smaller text. The theme's 13px is 1.
        zoom: (scale) => { view.dom.style.fontSize = `${13 * scale}px`; view.requestMeasure(); },
        destroy: () => view.destroy(),
    };
}
