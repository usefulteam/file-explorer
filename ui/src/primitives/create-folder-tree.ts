import { createSignal } from "solid-js";
import { fileService } from "~/services/file-service";
import { notifyError } from "~/services/notify";
import type { FileSystemItem } from "~/types/explorer";

const without = <T>(set: ReadonlySet<T>, value: T) =>
	new Set([...set].filter((v) => v !== value));

/** State of the sidebar's folder tree: subfolders are loaded when a folder is first opened. */
export function createFolderTree() {
	const [loaded, setLoaded] = createSignal<
		ReadonlyMap<string, FileSystemItem[]>
	>(new Map());
	const [expanded, setExpanded] = createSignal<ReadonlySet<string>>(new Set());
	const [loading, setLoading] = createSignal<ReadonlySet<string>>(new Set());

	// Per folder, only the latest request may write its result.
	const tokens = new Map<string, number>();

	const load = async (id: string, isRefresh = false) => {
		const token = (tokens.get(id) ?? 0) + 1;
		tokens.set(id, token);
		const isLatest = () => tokens.get(id) === token;
		if (!isRefresh) setLoading((ids) => new Set(ids).add(id));
		try {
			const folders = await fileService.getFolderChildren(id);
			if (isLatest()) setLoaded((map) => new Map(map).set(id, folders));
		} catch (error) {
			if (!isLatest()) return;
			setLoaded((map) => new Map([...map].filter(([key]) => key !== id)));
			setExpanded((ids) => without(ids, id));
			// On a refresh, the folder is probably just gone.
			if (!isRefresh) notifyError(error);
		} finally {
			if (isLatest()) setLoading((ids) => without(ids, id));
		}
	};

	/** Load the subfolders of a folder, unless that was done already. */
	const open = (id: string) => {
		if (!loaded().has(id) && !loading().has(id)) void load(id);
	};

	const setIsExpanded = (id: string, isExpanded: boolean) => {
		setExpanded((ids) =>
			isExpanded ? new Set(ids).add(id) : without(ids, id),
		);
		if (isExpanded) open(id);
	};

	/** Folders may have changed: load the expanded ones again, and the others when they are opened. */
	const refresh = () => {
		const visible = [...loaded().keys()].filter((id) => expanded().has(id));
		setLoaded(
			(map) => new Map([...map].filter(([id]) => visible.includes(id))),
		);
		for (const id of visible) void load(id, true);
	};

	return {
		/** Subfolders of a folder, or undefined if they aren't loaded. */
		childrenOf: (id: string) => loaded().get(id),
		isExpanded: (id: string) => expanded().has(id),
		isLoading: (id: string) => loading().has(id),
		open,
		setIsExpanded,
		refresh,
	};
}

export type FolderTree = ReturnType<typeof createFolderTree>;
