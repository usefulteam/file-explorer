import { createSignal } from "solid-js";
import { fileService } from "~/services/file-service";
import { notifyError } from "~/services/notify";
import type { ClipboardOperation, FileSystemItem } from "~/types/explorer";

export interface ClipboardState {
	items: FileSystemItem[];
	operation: ClipboardOperation;
}

export function createClipboard(onRefresh: () => void) {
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
		try {
			await fileService.pasteItems(current.items, target, current.operation);
		} catch (error) {
			notifyError(error);
		}
		onRefresh();
	};

	return { clipboard, copy, cut, paste };
}
