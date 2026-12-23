import {
	FileType,
	RECENT_ID,
	ROOT_ID,
	type Breadcrumb,
	type ClipboardOperation,
	type FileSystemItem,
	type TextFileContent,
} from "~/types/explorer";
import { detectType } from "~/utils/file-type";
import {
	baseName,
	freeName,
	joinPath,
	normalizePath,
	parentOf,
	splitName,
} from "~/utils/path";
import { ApiError, authenticatedUrl, request, requestJson } from "./api";
import { __ } from "./i18n";
import {
	addRecent,
	forgetPath,
	pins,
	recent,
	renamePaths,
} from "./local-paths";
import { notify } from "./notify";

// The file operations of the UI, on top of the plugin's REST API. Ids are WP-relative paths.

/** The item object of the REST API (see README.md). */
interface ApiItem {
	name: string;
	wppath: string | null;
	permsn: string;
	size: number | null;
	lastmodunix: number | null;
	type: "f" | "d";
}

interface Envelope<T> {
	success: boolean;
	message: string;
	data: T;
}

const toItem = (raw: ApiItem): FileSystemItem => {
	const id = raw.wppath ?? `/${raw.name}`;
	const isDir = raw.type === "d";
	return {
		id,
		parentId: parentOf(id),
		name: raw.name,
		type: isDir ? FileType.FOLDER : detectType(raw.name),
		size: isDir ? undefined : (raw.size ?? undefined),
		updatedAt: raw.lastmodunix
			? new Date(raw.lastmodunix * 1000).toISOString()
			: "",
		mode: raw.permsn.slice(-3) || undefined,
	};
};

/** A folder known by its path only. */
export const folderItem = (id: string, name: string): FileSystemItem => ({
	id,
	parentId: parentOf(id),
	name,
	type: FileType.FOLDER,
	updatedAt: "",
});

const itemRequest = async (
	route: string,
	method: "POST" | "PUT" | "PATCH",
	body: Record<string, unknown> | FormData,
) =>
	toItem((await requestJson<Envelope<ApiItem>>(route, { method, body })).data);

async function listDirectory(path: string) {
	const { data, truncated } = await requestJson<
		Envelope<ApiItem[]> & { truncated: boolean }
	>("/files", { query: { path, include_hidden: true } });
	return { items: data.map(toItem), truncated };
}

/** Whether the server says that a path can't be opened, as opposed to a temporary failure. */
const isBadPath = (error: unknown) =>
	error instanceof ApiError && [400, 403, 404].includes(error.status);

/** Recent files that still exist, latest first. The API lists directories only, so ask for those. */
async function getRecentItems(): Promise<FileSystemItem[]> {
	const paths = recent.read();
	const found = new Map<string, FileSystemItem>();
	await Promise.all(
		[...new Set(paths.map(parentOf))].map(async (dir) => {
			try {
				for (const item of (await listDirectory(dir)).items)
					found.set(item.id, item);
			} catch (error) {
				if (!isBadPath(error)) throw error;
			}
		}),
	);
	return paths.flatMap((path) => found.get(path) ?? []);
}

async function getItems(id: string): Promise<FileSystemItem[]> {
	if (id === RECENT_ID) return getRecentItems();
	const { items, truncated } = await listDirectory(id);
	if (truncated)
		notify(
			__(
				"This folder is too big: only the first %d items are shown.",
				items.length,
			),
		);
	return items;
}

function getPath(id: string): Breadcrumb[] {
	if (id === RECENT_ID) return [{ id, name: __("Recent") }];
	const crumbs: Breadcrumb[] = [{ id: ROOT_ID, name: __("Site root") }];
	for (const name of id.split("/").filter(Boolean))
		crumbs.push({ id: joinPath(crumbs.at(-1)!.id, name), name });
	return crumbs;
}

/** The folder a typed path leads to, or null if there is none. */
async function resolvePath(input: string): Promise<string | null> {
	if (input.trim().toLowerCase() === RECENT_ID) return RECENT_ID;
	const path = normalizePath(input);
	try {
		await listDirectory(path);
		return path;
	} catch (error) {
		if (isBadPath(error)) return null;
		throw error;
	}
}

/**
 * Run `create` with a name that is free in `dir`. If the name gets taken in the meantime (409),
 * try the next one.
 */
async function withFreeName<T>(
	dir: string,
	name: string,
	options: { isDir?: boolean; copySuffix?: string },
	create: (path: string) => Promise<T>,
): Promise<T> {
	const taken = new Set(
		(await listDirectory(dir)).items.map((i) => i.name.toLowerCase()),
	);
	for (let attempt = 1; ; attempt++) {
		const candidate = freeName(name, taken, options);
		try {
			return await create(joinPath(dir, candidate));
		} catch (error) {
			const isTaken = error instanceof ApiError && error.status === 409;
			if (!isTaken || attempt === 5) throw error;
			taken.add(candidate.toLowerCase());
		}
	}
}

/** Run `action` for each entry, continuing after failures; then report those together. */
async function forEach<T>(
	entries: readonly T[],
	action: (entry: T, index: number) => Promise<unknown>,
): Promise<void> {
	const failures: unknown[] = [];
	for (const [index, entry] of entries.entries()) {
		try {
			await action(entry, index);
		} catch (error) {
			// Without a session, the others would fail too.
			if (error instanceof ApiError && error.status === 401) throw error;
			failures.push(error);
		}
	}
	if (failures.length === 0) return;
	if (entries.length === 1) throw failures[0];
	throw new Error(
		__(
			"%1$d of %2$d items failed: %3$s",
			failures.length,
			entries.length,
			(failures[0] as Error).message,
		),
	);
}

async function pasteItems(
	items: readonly FileSystemItem[],
	target: string,
	operation: ClipboardOperation,
) {
	await forEach(items, async (item) => {
		const sameFolder = parentOf(item.id) === target;
		if (operation === "move" && sameFolder) return;
		await withFreeName(
			target,
			item.name,
			{
				isDir: item.type === FileType.FOLDER,
				copySuffix: sameFolder ? __(" - Copy") : "",
			},
			async (destination) => {
				const body = { path: item.id, destination };
				if (operation === "copy")
					return itemRequest("/files/copy", "POST", body);
				const moved = await itemRequest("/files/move", "PATCH", body);
				renamePaths(item.id, moved.id);
				return moved;
			},
		);
	});
}

const deleteItems = (ids: readonly string[]) =>
	forEach(ids, async (path) => {
		await requestJson("/files", {
			method: "DELETE",
			query: { path, recursive: true },
		});
		forgetPath(path);
	});

/** One request per file, so that PHP's size limit applies to each instead of to all together. */
const uploadFiles = (
	destination: string,
	files: FileList | File[],
	onProgress: (current: number, total: number) => void,
) =>
	forEach(Array.from(files), (file, index) => {
		onProgress(index + 1, files.length);
		const body = new FormData();
		body.set("file", file);
		body.set("destination", destination);
		return itemRequest("/files/upload", "POST", body);
	});

/** Zip items into `<name>.zip` (one item) or `Archive.zip`, next to the first one. */
const zipItems = (ids: readonly string[]) =>
	withFreeName(
		parentOf(ids[0]),
		ids.length === 1 ? `${baseName(ids[0])}.zip` : "Archive.zip",
		{},
		(destination) =>
			itemRequest("/archives", "POST", { paths: ids, destination }),
	);

/** Extract a zip into a new folder next to it, named after the archive. */
const unzipItem = (id: string) =>
	withFreeName(
		parentOf(id),
		splitName(baseName(id), false)[0],
		{ isDir: true },
		(destination) =>
			requestJson("/archives/extract", {
				method: "POST",
				body: { path: id, destination },
			}),
	);

async function renameItem(id: string, name: string): Promise<FileSystemItem> {
	const item = await itemRequest("/files/rename", "PATCH", {
		path: id,
		new_name: name,
	});
	renamePaths(id, item.id);
	return item;
}

/**
 * Save a text file and return its new modification time. With `lastModUnix`, a file that was
 * modified at another time isn't replaced (409).
 */
const writeTextFile = async (
	path: string,
	content: string,
	lastModUnix: number | null,
) =>
	(
		await requestJson<Envelope<ApiItem>>("/files/content", {
			method: "PUT",
			body: {
				path,
				content,
				...(lastModUnix !== null && { lastmodunix: lastModUnix }),
			},
		})
	).data.lastmodunix;

/** URL that shows an image, video or audio file. */
const mediaUrl = (id: string) =>
	authenticatedUrl("/files/download", { path: id, inline: true });

/** Start a browser download of a file. */
async function download(item: FileSystemItem) {
	// The browser would save an error response as the file, so check with a single byte first. This
	// also renews an expired nonce. An empty file has no first byte (416).
	await request("/files/download", {
		query: { path: item.id },
		headers: { Range: "bytes=0-0" },
	}).catch((error) => {
		if (!(error instanceof ApiError && error.status === 416)) throw error;
	});
	const link = document.createElement("a");
	link.href = authenticatedUrl("/files/download", { path: item.id });
	link.download = item.name;
	document.body.appendChild(link);
	link.click();
	link.remove();
}

export const fileService = {
	getItems,
	getPath,
	resolvePath,
	getFolderChildren: async (id: string) =>
		(await listDirectory(id)).items.filter((i) => i.type === FileType.FOLDER),
	createFolder: (dir: string, name: string) =>
		withFreeName(dir, name, { isDir: true }, (path) =>
			itemRequest("/files/mkdir", "POST", { path }),
		),
	createFile: (dir: string, name: string) =>
		withFreeName(dir, name, {}, (path) =>
			itemRequest("/files/content", "POST", { path, content: "" }),
		),
	renameItem,
	readTextFile: async (path: string) =>
		(
			await requestJson<Envelope<TextFileContent>>("/files/content", {
				query: { path },
			})
		).data,
	writeTextFile,
	pasteItems,
	deleteItems,
	zipItems,
	unzipItem,
	/** With `fileMode`: applies to everything inside a folder. */
	chmodItem: (path: string, mode: string, fileMode?: string) =>
		itemRequest("/files/chmod", "PATCH", {
			path,
			mode,
			...(fileMode && { recursive: true, file_mode: fileMode }),
		}),
	uploadFiles,
	download,
	mediaUrl,
	trackActivity: addRecent,

	/** Quick Access pins, shared by the sidebar and context menu. */
	pinnedItems: () => pins.paths().map((id) => folderItem(id, baseName(id))),
	isPinned: (id: string) => pins.paths().includes(id),
	togglePin: (id: string) =>
		pins.update((paths) =>
			paths.includes(id) ? paths.filter((p) => p !== id) : [...paths, id],
		),
};
