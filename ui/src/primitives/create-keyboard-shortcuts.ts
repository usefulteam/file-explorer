import { onSettled } from "solid-js";
import type { FileSystemItem, ViewMode } from "~/types/explorer";
import type { SelectFn } from "./create-selection";

interface KeyboardShortcutsOptions {
	items: () => FileSystemItem[];
	viewMode: () => ViewMode;
	selectedIds: () => string[];
	lastFocusedId: () => string | null;
	/** A dialog or menu is open: keys belong to it, not to the file list behind it. */
	isSuspended: () => boolean;
	select: SelectFn;
	onCopy: () => void;
	onCut: () => void;
	onPaste: () => void;
	onDelete: () => void;
	onRename: (id: string) => void;
	onOpen: (item: FileSystemItem) => void;
}

/** Rendered file items, in display order. */
const itemElements = () => [
	...document.querySelectorAll<HTMLElement>("[data-item-id]"),
];

/** Items in the first row: the grid fits as many columns as the available width allows. */
const gridColumns = (elements: HTMLElement[]) =>
	Math.max(
		1,
		elements.filter((el) => el.offsetTop === elements[0].offsetTop).length,
	);

const NAV_KEYS = [
	"ArrowUp",
	"ArrowDown",
	"ArrowLeft",
	"ArrowRight",
	"Home",
	"End",
];

export function createKeyboardShortcuts(options: KeyboardShortcutsOptions) {
	const handleKeyDown = (e: KeyboardEvent) => {
		if (e.defaultPrevented || options.isSuspended()) return;
		const target = e.target as HTMLElement;
		if (
			target.tagName === "INPUT" ||
			target.tagName === "TEXTAREA" ||
			target.isContentEditable
		)
			return;

		const items = options.items();
		const selectedIds = options.selectedIds();
		const cmdCtrl = e.metaKey || e.ctrlKey;
		const key = e.key.toLowerCase();

		if (cmdCtrl && key === "a") {
			if (items.length > 0) {
				e.preventDefault();
				options.select(
					items.map((i) => i.id),
					"set",
				);
			}
			return;
		}

		if (cmdCtrl && key === "c") {
			// Selected text (e.g. in the details pane) wins over selected files.
			if (selectedIds.length > 0 && !window.getSelection()?.toString()) {
				e.preventDefault();
				options.onCopy();
			}
			return;
		}

		if (cmdCtrl && key === "x") {
			if (selectedIds.length > 0) {
				e.preventDefault();
				options.onCut();
			}
			return;
		}

		if (cmdCtrl && key === "v") {
			e.preventDefault();
			options.onPaste();
			return;
		}

		if (e.key === "Delete") {
			if (selectedIds.length > 0) {
				e.preventDefault();
				options.onDelete();
			}
			return;
		}

		if (e.key === "F2") {
			if (selectedIds.length === 1) {
				e.preventDefault();
				options.onRename(selectedIds[0]);
			}
			return;
		}

		if (e.key === "Enter") {
			// Enter presses a focused button.
			if (target.closest("button, a")) return;
			if (selectedIds.length === 1) {
				const item = items.find((i) => i.id === selectedIds[0]);
				if (item) {
					e.preventDefault();
					options.onOpen(item);
				}
			}
			return;
		}

		if (!NAV_KEYS.includes(e.key) || items.length === 0) return;
		e.preventDefault();

		const elements = itemElements();
		const cols = options.viewMode() === "grid" ? gridColumns(elements) : 1;
		const lastFocusedId = options.lastFocusedId();
		const currentIndex = items.findIndex((i) => i.id === lastFocusedId);

		let nextIndex = -1;
		if (currentIndex === -1)
			nextIndex = e.key === "ArrowUp" || e.key === "End" ? items.length - 1 : 0;
		else
			switch (e.key) {
				case "ArrowDown":
					nextIndex = currentIndex + cols;
					if (nextIndex >= items.length && currentIndex < items.length - 1)
						nextIndex = items.length - 1;
					break;
				case "ArrowUp":
					nextIndex = currentIndex - cols;
					if (nextIndex < 0 && currentIndex > 0) nextIndex = 0;
					break;
				case "ArrowRight":
					nextIndex = currentIndex + 1;
					break;
				case "ArrowLeft":
					nextIndex = currentIndex - 1;
					break;
				case "Home":
					nextIndex = 0;
					break;
				case "End":
					nextIndex = items.length - 1;
					break;
			}

		if (nextIndex >= 0 && nextIndex < items.length) {
			options.select(items[nextIndex].id, e.shiftKey ? "range" : "set");
			elements[nextIndex]?.scrollIntoView({ block: "nearest" });
		}
	};

	onSettled(() => {
		window.addEventListener("keydown", handleKeyDown);
		return () => window.removeEventListener("keydown", handleKeyDown);
	});
}
