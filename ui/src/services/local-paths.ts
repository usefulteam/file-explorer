import { createSignal } from "solid-js";
import { config } from "./config";

// Quick Access pins and recent files. The API has no place for them, so they live in this browser.

const MAX_RECENT = 20;

function createPathList(name: string) {
	const key = `${config.storageKey}:${name}`;

	const read = (): string[] => {
		try {
			const saved: unknown = JSON.parse(localStorage.getItem(key) ?? "[]");
			return Array.isArray(saved)
				? saved.filter((path) => typeof path === "string")
				: [];
		} catch {
			return []; // Storage unavailable, or not ours.
		}
	};

	const [paths, setPaths] = createSignal<string[]>(read());

	const update = (change: (paths: string[]) => string[]) => {
		// Read again: another tab may have changed the list.
		const next = change(read());
		setPaths(next);
		try {
			localStorage.setItem(key, JSON.stringify(next));
		} catch {
			// The list still applies until the page is closed.
		}
	};

	return { paths, read, update };
}

export const pins = createPathList("pins");
export const recent = createPathList("recent");

const isWithin = (path: string, parent: string) =>
	path === parent || path.startsWith(`${parent}/`);

export const addRecent = (path: string) =>
	recent.update((paths) =>
		[path, ...paths.filter((p) => p !== path)].slice(0, MAX_RECENT),
	);

/** An item was moved or renamed: follow it, and everything inside it. */
export function renamePaths(from: string, to: string) {
	for (const list of [pins, recent])
		if (list.read().some((path) => isWithin(path, from)))
			list.update((paths) =>
				paths.map((path) =>
					isWithin(path, from) ? to + path.slice(from.length) : path,
				),
			);
}

/** An item was deleted: forget it, and everything inside it. */
export function forgetPath(gone: string) {
	for (const list of [pins, recent])
		if (list.read().some((path) => isWithin(path, gone)))
			list.update((paths) => paths.filter((path) => !isWithin(path, gone)));
}
