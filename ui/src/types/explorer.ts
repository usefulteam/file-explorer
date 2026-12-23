export enum FileType {
	FOLDER = "folder",
	IMAGE = "image",
	TEXT = "text",
	CODE = "code",
	VIDEO = "video",
	AUDIO = "audio",
	UNKNOWN = "unknown",
}

/** Id of the WordPress root directory. */
export const ROOT_ID = "/";

/** Id of the list of recently opened files, which isn't a directory. */
export const RECENT_ID = "recent";

/** A file or directory. `id` is its WP-relative path, e.g. `/wp-content/a.txt`. */
export interface FileSystemItem {
	id: string;
	parentId: string | null;
	name: string;
	type: FileType;
	/** In bytes (files only). */
	size?: number;
	/** ISO 8601, or empty if unknown. */
	updatedAt: string;
	/** Permission bits in octal, e.g. "755". */
	mode?: string;
}

export interface TextFileContent {
	content: string;
	/** Whether the current user may save this file. */
	editable: boolean;
	/** When it was last modified (Unix time). */
	lastmodunix: number | null;
}

export interface Breadcrumb {
	id: string;
	name: string;
}

export type ViewMode = "grid" | "list" | "details";

export type SortField = "name" | "date" | "size" | "type";
export type SortOrder = "asc" | "desc";

export type SelectMode = "set" | "toggle" | "range";

export type ClipboardOperation = "copy" | "move";
