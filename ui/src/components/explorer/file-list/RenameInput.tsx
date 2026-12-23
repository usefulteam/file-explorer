import { createSignal } from "solid-js";
import { __ } from "~/services/i18n";

interface RenameInputProps {
	initialValue: string;
	/** Select only the part before the extension (files), so typing keeps `.pdf` etc. */
	selectStem?: boolean;
	onCommit: (value: string) => void;
	onCancel: () => void;
	class?: string;
}

/** End of the part of `name` to pre-select: before the last `.`, unless it's a dotfile. */
const stemEnd = (name: string) => {
	const dot = name.lastIndexOf(".");
	return dot > 0 ? dot : name.length;
};

export default function RenameInput(props: RenameInputProps) {
	const [value, setValue] = createSignal(props.initialValue);
	// Enter/Escape unmount the input, which fires blur — commit only once.
	let done = false;

	const finish = (commit: boolean) => {
		if (done) return;
		done = true;
		if (commit) props.onCommit(value());
		else props.onCancel();
	};

	// Solid calls refs before insertion: focus once attached. Selecting from the start also scrolls
	// a long name back to its beginning.
	const focusAndSelect = (el: HTMLInputElement) =>
		queueMicrotask(() => {
			el.focus();
			const end = props.selectStem
				? stemEnd(props.initialValue)
				: props.initialValue.length;
			el.setSelectionRange(0, end, "backward");
		});

	return (
		<input
			data-component="RenameInput"
			ref={focusAndSelect}
			type="text"
			value={value()}
			title={value()}
			aria-label={__("Rename")}
			spellcheck="false"
			onInput={(e) => setValue(e.currentTarget.value)}
			onKeyDown={(e) => {
				e.stopPropagation();
				// Enter and Escape also control the input of e.g. Japanese characters.
				if (e.isComposing) return;
				if (e.key === "Enter") finish(true);
				else if (e.key === "Escape") finish(false);
			}}
			onBlur={() => finish(true)}
			onClick={(e) => e.stopPropagation()}
			onDblClick={(e) => e.stopPropagation()}
			onPointerDown={(e) => e.stopPropagation()}
			class={`min-w-0 rounded border border-accent bg-main px-1.5 py-0.5 text-xs text-primary shadow-xs outline-none ${props.class ?? ""}`}
		/>
	);
}
