import { createSignal } from "solid-js";
import { fileService } from "~/services/file-service";
import type { ClipboardOperation, FileSystemItem } from "~/types/explorer";

export interface ClipboardState {
	items: FileSystemItem[];
	operation: ClipboardOperation;
}

/** @param mutate Runs a file operation, reports its failure and shows the result. */
export function createClipboard(
	mutate: (run: () => Promise<unknown>) => Promise<void>,
) {
	const [clipboard, setClipboard] = createSignal<ClipboardState | null>(null);

	const copy = (items: FileSystemItem[]) => {
		if (items.length > 0) setClipboard({ items, operation: "copy" });
	};

	const cut = (items: FileSystemItem[]) => {
		if (items.length > 0) setClipboard({ items, operation: "move" });
	};

	const paste = async (target: string) => {
		const current = clipboard();
		if (!current) return;
		// Cut items can be pasted only once, and some may be gone even if others failed.
		if (current.operation === "move") setClipboard(null);
		await mutate(() =>
			fileService.pasteItems(current.items, target, current.operation),
		);
	};

	return { clipboard, copy, cut, paste };
}
