import { createSignal, type Accessor } from "solid-js";
import type { FileSystemItem } from "~/types/explorer";

interface ContextMenuState {
	isOpen: boolean;
	x: number;
	y: number;
	item: FileSystemItem | null;
	/** Opened on a sidebar folder, which may not be part of the current folder or selection. */
	isSidebar: boolean;
}

export function createExplorerContextMenu(items: Accessor<FileSystemItem[]>) {
	const [contextMenu, setContextMenu] = createSignal<ContextMenuState>({
		isOpen: false,
		x: 0,
		y: 0,
		item: null,
		isSidebar: false,
	});

	const openContextMenu = (id: string | null, x: number, y: number) => {
		const item = id ? (items().find((i) => i.id === id) ?? null) : null;
		setContextMenu({ isOpen: true, x, y, item, isSidebar: false });
	};

	const openSidebarMenu = (item: FileSystemItem, x: number, y: number) =>
		setContextMenu({ isOpen: true, x, y, item, isSidebar: true });

	const closeContextMenu = () =>
		setContextMenu((menu) => ({ ...menu, isOpen: false }));

	return { contextMenu, openContextMenu, openSidebarMenu, closeContextMenu };
}
