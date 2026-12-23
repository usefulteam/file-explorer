import { createSignal, onSettled, type Accessor } from "solid-js";
import { fileService } from "~/services/file-service";
import { __ } from "~/services/i18n";
import { notify, notifyError } from "~/services/notify";
import type { FileSystemItem } from "~/types/explorer";

interface FileSystemOptions {
	/** The current folder was (re)loaded with these items. */
	onLoaded: (items: FileSystemItem[]) => void;
	/** An item was renamed, which changes its id. */
	onRenamed: (oldId: string, newId: string) => void;
}

export function createFileSystem(
	currentPathId: Accessor<string>,
	options: FileSystemOptions,
) {
	const [items, setItems] = createSignal<FileSystemItem[]>([]);
	const [isLoading, setIsLoading] = createSignal(true);
	const [renamingId, setRenamingId] = createSignal<string | null>(null);

	// Only the latest request may write results (fast navigation can resolve out of order).
	let loadToken = 0;

	const loadFolder = async (id: string) => {
		const token = ++loadToken;
		setIsLoading(true);
		try {
			const folderItems = await fileService.getItems(id);
			if (token !== loadToken) return;
			setItems(folderItems);
			options.onLoaded(folderItems);
		} catch (error) {
			if (token !== loadToken) return;
			setItems([]);
			options.onLoaded([]);
			notifyError(error);
		} finally {
			if (token === loadToken) setIsLoading(false);
		}
	};

	/** Open a newly navigated-to folder. Call this whenever the path changes. */
	const openFolder = (id: string) => {
		setRenamingId(null);
		void loadFolder(id);
	};

	onSettled(() => openFolder(currentPathId()));

	const reloadCurrent = () => loadFolder(currentPathId());

	/** Run a mutation, then reload the current folder (spinner shown meanwhile). */
	const mutate = async (run: () => Promise<unknown>) => {
		setIsLoading(true);
		try {
			await run();
		} catch (error) {
			notifyError(error);
		}
		await reloadCurrent();
	};

	/** Create an item in the current folder, then let the user name it. */
	const create = async (run: (dir: string) => Promise<FileSystemItem>) => {
		const dir = currentPathId();
		try {
			const newItem = await run(dir);
			if (currentPathId() !== dir) return;
			await loadFolder(dir);
			if (currentPathId() === dir) setRenamingId(newItem.id);
		} catch (error) {
			notifyError(error);
		}
	};

	const renameItem = async (id: string, newName: string) => {
		const name = newName.trim();
		const item = items().find((i) => i.id === id);
		if (!name || item?.name === name) {
			setRenamingId(null);
			return;
		}

		try {
			// The id is the path, so it changes with the name.
			const updated = await fileService.renameItem(id, name);
			setItems((prev) => prev.map((i) => (i.id === id ? updated : i)));
			options.onRenamed(id, updated.id);
		} catch (error) {
			notifyError(error);
		} finally {
			setRenamingId(null);
		}
	};

	return {
		items,
		isLoading,
		openFolder,
		reloadCurrent,
		mutate,
		createFolder: () =>
			create((dir) => fileService.createFolder(dir, __("New Folder"))),
		createFile: () =>
			create((dir) =>
				fileService.createFile(dir, `${__("New Text Document")}.txt`),
			),
		renameItem,
		moveItems: (sources: FileSystemItem[], targetId: string) =>
			mutate(() => fileService.pasteItems(sources, targetId, "move")),
		uploadFiles: (files: FileList | File[]) => {
			const target = currentPathId();
			return mutate(async () => {
				await fileService.uploadFiles(target, files);
				notify(__("Upload complete."));
			});
		},
		renamingId,
		setRenamingId,
	};
}
