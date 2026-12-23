import { createSignal, onSettled, type Accessor } from "solid-js";
import { fileService } from "~/services/file-service";
import { __ } from "~/services/i18n";
import { notify, notifyError } from "~/services/notify";
import { FileType, type FileSystemItem } from "~/types/explorer";
import { createLeaveWarning } from "./create-leave-warning";

interface FileSystemOptions {
	/** The current folder was (re)loaded with these items. */
	onLoaded: (items: FileSystemItem[]) => void;
	/** An item was renamed, which changes its id. */
	onRenamed: (oldId: string, newId: string) => void;
	/** Folders may have been added, removed or renamed. */
	onFoldersChanged: () => void;
}

export function createFileSystem(
	currentPathId: Accessor<string>,
	options: FileSystemOptions,
) {
	const [items, setItems] = createSignal<FileSystemItem[]>([]);
	const [isLoading, setIsLoading] = createSignal(true);
	const [loadError, setLoadError] = createSignal<string | null>(null);
	/** What a long operation is doing. */
	const [progress, setProgress] = createSignal<string | null>(null);
	const [renamingId, setRenamingId] = createSignal<string | null>(null);

	// Only the latest request may write results (fast navigation can resolve out of order).
	let loadToken = 0;

	/** Operations that closing the page would interrupt. */
	let running = 0;
	createLeaveWarning(() => running > 0);

	const loadFolder = async (id: string) => {
		const token = ++loadToken;
		setIsLoading(true);
		try {
			const folderItems = await fileService.getItems(id);
			if (token !== loadToken) return;
			setItems(folderItems);
			setLoadError(null);
			options.onLoaded(folderItems);
		} catch (error) {
			if (token !== loadToken) return;
			console.error(error);
			setItems([]);
			setLoadError(
				(error instanceof Error && error.message) || __("Something went wrong"),
			);
			options.onLoaded([]);
		} finally {
			if (token === loadToken) setIsLoading(false);
		}
	};

	/** Open a newly navigated-to folder. Call this whenever the path changes. */
	const openFolder = (id: string) => {
		setRenamingId(null);
		// Nothing of the old folder may be selected or deleted while the new one loads.
		setItems([]);
		setLoadError(null);
		options.onLoaded([]);
		void loadFolder(id);
	};

	onSettled(() => openFolder(currentPathId()));

	const reloadCurrent = () => loadFolder(currentPathId());

	/** Run a mutation, then reload the current folder, which looks busy meanwhile. */
	const mutate = async (run: () => Promise<unknown>) => {
		setIsLoading(true);
		running++;
		try {
			await run();
		} catch (error) {
			notifyError(error);
		} finally {
			running--;
		}
		await reloadCurrent();
		options.onFoldersChanged();
	};

	/** Create an item in the current folder, then let the user name it. */
	const create = async (run: (dir: string) => Promise<FileSystemItem>) => {
		const dir = currentPathId();
		try {
			const newItem = await run(dir);
			if (newItem.type === FileType.FOLDER) options.onFoldersChanged();
			if (currentPathId() !== dir) return;
			await loadFolder(dir);
			if (currentPathId() === dir) setRenamingId(newItem.id);
		} catch (error) {
			notifyError(error);
		}
	};

	/** Close the name field of an item, unless another one is being renamed by now. */
	const stopRenaming = (id: string) =>
		setRenamingId((current) => (current === id ? null : current));

	const renameItem = async (id: string, newName: string) => {
		const name = newName.trim();
		const item = items().find((i) => i.id === id);
		if (!name || item?.name === name) return stopRenaming(id);

		try {
			// The id is the path, so it changes with the name.
			const updated = await fileService.renameItem(id, name);
			setItems((prev) => prev.map((i) => (i.id === id ? updated : i)));
			options.onRenamed(id, updated.id);
			// WordPress takes some characters out of names.
			if (updated.name !== name)
				notify(__('The name was changed to "%s".', updated.name));
			if (updated.type === FileType.FOLDER) options.onFoldersChanged();
		} catch (error) {
			notifyError(error);
		} finally {
			stopRenaming(id);
		}
	};

	return {
		items,
		isLoading,
		loadError,
		progress,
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
				try {
					await fileService.uploadFiles(target, files, (current, total) =>
						setProgress(__("Uploading %1$d of %2$d...", current, total)),
					);
					notify(__("Upload complete."));
				} finally {
					setProgress(null);
				}
			});
		},
		renamingId,
		setRenamingId,
	};
}
