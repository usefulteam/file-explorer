import { ROOT_ID } from "~/types/explorer";

export const joinPath = (dir: string, name: string) =>
	dir === ROOT_ID ? `/${name}` : `${dir}/${name}`;

export const baseName = (path: string) => path.slice(path.lastIndexOf("/") + 1);

/** Parent directory of a path; the root is its own parent. */
export const parentOf = (path: string) => {
	const index = path.lastIndexOf("/");
	return index <= 0 ? ROOT_ID : path.slice(0, index);
};

/** What the user typed as a path: `\` and doubled slashes accepted, `.` and `..` resolved. */
export function normalizePath(input: string): string {
	const segments: string[] = [];
	for (const segment of input.trim().split(/[\\/]+/)) {
		if (segment === "..") segments.pop();
		else if (segment && segment !== ".") segments.push(segment);
	}
	return ROOT_ID + segments.join("/");
}

/** Split `name.ext` (folders and dotfiles keep the whole name). */
export function splitName(
	name: string,
	isDir: boolean,
): [stem: string, ext: string] {
	const dot = isDir ? -1 : name.lastIndexOf(".");
	return dot > 0 ? [name.slice(0, dot), name.slice(dot)] : [name, ""];
}

/**
 * First name that isn't in `taken` (lowercase names, as some servers ignore case): `name`, then
 * `name (2)`, `name (3)`... With `copySuffix`: `name - Copy`, `name - Copy (2)`...
 */
export function freeName(
	name: string,
	taken: ReadonlySet<string>,
	{ isDir = false, copySuffix = "" } = {},
): string {
	const isFree = (candidate: string) => !taken.has(candidate.toLowerCase());
	if (isFree(name)) return name;
	const [stem, ext] = splitName(name, isDir);
	const base = stem + copySuffix;
	if (copySuffix && isFree(base + ext)) return base + ext;
	for (let i = 2; ; i++) {
		const candidate = `${base} (${i})${ext}`;
		if (isFree(candidate)) return candidate;
	}
}
