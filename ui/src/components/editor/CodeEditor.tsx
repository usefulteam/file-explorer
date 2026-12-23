import {
	autocompletion,
	closeBrackets,
	closeBracketsKeymap,
	completionKeymap,
} from "@codemirror/autocomplete";
import {
	defaultKeymap,
	history,
	historyKeymap,
	indentWithTab,
} from "@codemirror/commands";
import {
	bracketMatching,
	foldGutter,
	foldKeymap,
	HighlightStyle,
	indentOnInput,
	LanguageDescription,
	syntaxHighlighting,
} from "@codemirror/language";
import { languages } from "@codemirror/language-data";
import { highlightSelectionMatches, searchKeymap } from "@codemirror/search";
import { Compartment, EditorState } from "@codemirror/state";
import {
	crosshairCursor,
	drawSelection,
	dropCursor,
	EditorView,
	highlightActiveLine,
	highlightActiveLineGutter,
	highlightSpecialChars,
	keymap,
	lineNumbers,
	rectangularSelection,
} from "@codemirror/view";
import { tags as t } from "@lezer/highlight";
import { onSettled } from "solid-js";

export interface CodeEditorHandle {
	/** Whether there are changes since the file was opened or last saved. */
	isDirty: () => boolean;
	/** The current contents, and what to call once these are saved. */
	snapshot: () => { content: string; markSaved: () => void };
}

interface CodeEditorProps {
	initialValue: string;
	/** Used to pick (and lazy-load) the syntax mode by file name or extension. */
	filename: string;
	onSave?: () => void;
	ref?: (handle: CodeEditorHandle) => void;
	class?: string;
}

// Colors come from CSS variables (see `--code-*` in app.css), so the editor follows the app theme.
const editorTheme = EditorView.theme({
	"&": {
		height: "100%",
		backgroundColor: "var(--color-main)",
		color: "var(--color-primary)",
	},
	"&.cm-focused": { outline: "none" },
	".cm-scroller": {
		fontFamily: "var(--font-mono, ui-monospace, Consolas, monospace)",
		lineHeight: "1.6",
	},
	".cm-content": { caretColor: "var(--color-accent)" },
	".cm-cursor, .cm-dropCursor": { borderLeftColor: "var(--color-accent)" },
	".cm-selectionBackground, &.cm-focused > .cm-scroller > .cm-selectionLayer .cm-selectionBackground":
		{ backgroundColor: "rgb(var(--accent-color-rgb) / 0.25)" },
	".cm-gutters": {
		backgroundColor: "var(--color-sidebar)",
		color: "var(--color-secondary)",
		borderRight: "1px solid var(--color-base-border)",
	},
	".cm-activeLine": { backgroundColor: "var(--color-item-hover)" },
	".cm-activeLineGutter": {
		backgroundColor: "var(--color-item-hover)",
		color: "var(--color-primary)",
	},
	"&.cm-focused .cm-matchingBracket": {
		backgroundColor: "rgb(var(--accent-color-rgb) / 0.2)",
		outline: "1px solid rgb(var(--accent-color-rgb) / 0.5)",
	},
	".cm-searchMatch": { backgroundColor: "var(--color-mark-bg)" },
	".cm-searchMatch.cm-searchMatch-selected": {
		outline: "1px solid var(--color-accent)",
	},
	".cm-selectionMatch": {
		backgroundColor: "rgb(var(--accent-color-rgb) / 0.12)",
	},
	".cm-panels": {
		backgroundColor: "var(--color-sidebar)",
		color: "var(--color-primary)",
	},
	".cm-panels.cm-panels-top": {
		borderBottom: "1px solid var(--color-base-border)",
	},
	".cm-panels.cm-panels-bottom": {
		borderTop: "1px solid var(--color-base-border)",
	},
	".cm-textfield": {
		backgroundColor: "var(--color-main)",
		color: "var(--color-primary)",
		border: "1px solid var(--color-base-border)",
		borderRadius: "4px",
	},
	".cm-button": {
		backgroundImage: "none",
		backgroundColor: "var(--color-item-hover)",
		color: "var(--color-primary)",
		border: "1px solid var(--color-base-border)",
		borderRadius: "4px",
	},
	".cm-tooltip": {
		backgroundColor: "var(--color-main)",
		color: "var(--color-primary)",
		border: "1px solid var(--color-base-border)",
	},
	".cm-tooltip-autocomplete > ul > li[aria-selected]": {
		backgroundColor: "var(--color-accent)",
		color: "var(--color-accent-text)",
	},
	".cm-foldPlaceholder": {
		backgroundColor: "var(--color-item-hover)",
		color: "var(--color-secondary)",
		border: "none",
	},
});

const highlightStyle = HighlightStyle.define([
	{ tag: t.keyword, color: "var(--code-keyword)" },
	{ tag: [t.string, t.regexp, t.character], color: "var(--code-string)" },
	{
		tag: [t.comment, t.meta],
		color: "var(--code-comment)",
		fontStyle: "italic",
	},
	{
		tag: [t.number, t.bool, t.null, t.atom, t.unit],
		color: "var(--code-number)",
	},
	{
		tag: [t.function(t.variableName), t.function(t.propertyName), t.macroName],
		color: "var(--code-function)",
	},
	{ tag: [t.typeName, t.className, t.namespace], color: "var(--code-type)" },
	{ tag: t.tagName, color: "var(--code-tag)" },
	{ tag: t.attributeName, color: "var(--code-attribute)" },
	{ tag: [t.propertyName, t.labelName], color: "var(--code-property)" },
	{ tag: t.heading, color: "var(--code-heading)", fontWeight: "bold" },
	{ tag: t.strong, fontWeight: "bold" },
	{ tag: t.emphasis, fontStyle: "italic" },
	{ tag: t.strikethrough, textDecoration: "line-through" },
	{
		tag: [t.link, t.url],
		color: "var(--code-link)",
		textDecoration: "underline",
	},
	{ tag: t.invalid, color: "var(--code-invalid)" },
]);

/**
 * CodeMirror splits on any line break and joins with "\n" by default. Keep CRLF files CRLF on save;
 * files with mixed endings are normalized to "\n".
 */
const detectLineSeparator = (text: string) =>
	text.includes("\r\n") && !/(^|[^\r])\n/.test(text) ? "\r\n" : "\n";

export default function CodeEditor(props: CodeEditorProps) {
	let host!: HTMLDivElement;

	onSettled(() => {
		const language = new Compartment();
		const lineSeparator = detectLineSeparator(props.initialValue);

		const view = new EditorView({
			parent: host,
			state: EditorState.create({
				doc: props.initialValue,
				extensions: [
					lineNumbers(),
					highlightActiveLineGutter(),
					foldGutter(),
					highlightSpecialChars(),
					history(),
					drawSelection(),
					dropCursor(),
					EditorState.allowMultipleSelections.of(true),
					indentOnInput(),
					syntaxHighlighting(highlightStyle),
					bracketMatching(),
					closeBrackets(),
					autocompletion(),
					rectangularSelection(),
					crosshairCursor(),
					highlightActiveLine(),
					highlightSelectionMatches(),
					keymap.of([
						{
							key: "Mod-s",
							preventDefault: true,
							run: () => {
								props.onSave?.();
								return true;
							},
						},
						...closeBracketsKeymap,
						...defaultKeymap,
						...searchKeymap,
						...historyKeymap,
						...foldKeymap,
						...completionKeymap,
						indentWithTab,
					]),
					editorTheme,
					language.of([]),
				],
			}),
		});

		// The separator isn't an editor setting, as pasted text would then only be split at "\r\n".
		let saved = view.state.doc;
		props.ref?.({
			isDirty: () => !view.state.doc.eq(saved),
			snapshot: () => {
				const { doc } = view.state;
				return {
					content: doc.sliceString(0, doc.length, lineSeparator),
					markSaved: () => (saved = doc),
				};
			},
		});
		view.focus();

		// Each language lives in its own chunk; fetch only the one this file needs.
		let disposed = false;
		LanguageDescription.matchFilename(languages, props.filename)
			?.load()
			.then((support) => {
				if (!disposed)
					view.dispatch({ effects: language.reconfigure(support) });
			})
			.catch(() => {
				// No highlighting is fine; the editor still works as plain text.
			});

		return () => {
			disposed = true;
			view.destroy();
		};
	});

	return <div ref={host} class={props.class} />;
}
