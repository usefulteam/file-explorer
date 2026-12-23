import { createMemo, createSignal, type Accessor } from "solid-js";
import type { FileSystemItem, SelectMode } from "~/types/explorer";

export type SelectFn = (input: string | string[], mode?: SelectMode) => void;

export function createSelection(items: Accessor<FileSystemItem[]>) {
	const [ids, setSelectedIds] = createSignal<string[]>([]);
	// Never more than what is shown, so that nothing hidden (e.g. by the search) gets deleted.
	const selectedIds = createMemo(() => {
		const shown = new Set(items().map((i) => i.id));
		return ids().filter((id) => shown.has(id));
	});
	const [lastFocusedId, setLastFocusedId] = createSignal<string | null>(null);
	let anchorId: string | null = null;

	const setSingle = (id: string | null) => {
		setSelectedIds(id ? [id] : []);
		anchorId = id;
		setLastFocusedId(id);
	};

	const select: SelectFn = (input, mode = "set") => {
		// Array input (box selection).
		if (Array.isArray(input)) {
			const last = input.at(-1) ?? null;
			setSelectedIds(input);
			setLastFocusedId(last);
			anchorId = last;
			return;
		}

		const id = input;
		if (!id || mode === "set") return setSingle(id || null);

		if (mode === "toggle") {
			setSelectedIds((prev) =>
				prev.includes(id) ? prev.filter((i) => i !== id) : [...prev, id],
			);
			anchorId = id;
			setLastFocusedId(id);
			return;
		}

		// mode === "range"
		const list = items();
		const startIndex = list.findIndex((i) => i.id === (anchorId || id));
		const endIndex = list.findIndex((i) => i.id === id);
		if (startIndex === -1 || endIndex === -1) return setSingle(id);

		const min = Math.min(startIndex, endIndex);
		const max = Math.max(startIndex, endIndex);
		setSelectedIds(list.slice(min, max + 1).map((i) => i.id));
		setLastFocusedId(id);
	};

	/** Drop ids that are no longer listed (moved, deleted, or in another folder). */
	const retain = (listed: FileSystemItem[]) => {
		const ids = new Set(listed.map((i) => i.id));
		setSelectedIds((prev) =>
			prev.every((id) => ids.has(id)) ? prev : prev.filter((id) => ids.has(id)),
		);
	};

	/** Keep an item selected when its id changes. */
	const replaceId = (oldId: string, newId: string) => {
		const swap = (id: string | null) => (id === oldId ? newId : id);
		setSelectedIds((prev) => prev.map((id) => (id === oldId ? newId : id)));
		setLastFocusedId(swap);
		anchorId = swap(anchorId);
	};

	return {
		retain,
		replaceId,
		selectedIds,
		setSelectedIds,
		lastFocusedId,
		setLastFocusedId,
		select,
	};
}
