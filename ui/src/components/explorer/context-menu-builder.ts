import {
	Archive,
	Clipboard,
	CloudUpload,
	Copy,
	Download,
	FileArchive,
	FileText,
	FolderOpen,
	FolderPlus,
	Info,
	Pencil,
	Pin,
	PinOff,
	Scissors,
	Trash2,
} from "@lucide/solid";
import { config } from "~/services/config";
import { fileService } from "~/services/file-service";
import { __ } from "~/services/i18n";
import { FileType, ROOT_ID, type FileSystemItem } from "~/types/explorer";
import { pickFiles } from "~/utils/dom";
import type { ContextMenuItem } from "./ContextMenu";

interface MenuBuilderParams {
	item: FileSystemItem | null;
	/** The menu was opened on a sidebar folder: offer only what doesn't depend on the selection. */
	isSidebar: boolean;
	/** Whether items can be created in the current location. */
	canCreate: boolean;
	canPaste: boolean;
	selectedCount: number;
	onNavigate: (id: string) => void;
	onOpen: (item: FileSystemItem) => void;
	onCut: () => void;
	onCopy: () => void;
	onCopyFolder: (item: FileSystemItem) => void;
	onPaste: () => void;
	onDelete: () => void;
	onRename: (id: string) => void;
	onOpenProperties: () => void;
	onZip: () => void;
	onUnzip: (id: string) => void;
	onNewFolder: () => void;
	onNewFile: () => void;
	onUpload: (files: FileList) => void;
	onDownload: (item: FileSystemItem) => void;
}

const pinMenuItem = (item: FileSystemItem): ContextMenuItem => {
	const isPinned = fileService.isPinned(item.id);
	return {
		label: isPinned ? __("Unpin from Quick Access") : __("Pin to Quick Access"),
		icon: isPinned ? PinOff : Pin,
		action: () => fileService.togglePin(item.id),
	};
};

export function buildContextMenuItems(p: MenuBuilderParams): ContextMenuItem[] {
	const res: ContextMenuItem[] = [];
	const item = p.item;
	const { can } = config;

	if (item && p.isSidebar) {
		res.push({
			label: __("Open"),
			icon: FolderOpen,
			action: () => p.onNavigate(item.id),
		});
		if (item.id !== ROOT_ID) {
			if (can.write)
				res.push({
					label: __("Copy"),
					icon: Copy,
					action: () => p.onCopyFolder(item),
				});
			res.push(pinMenuItem(item));
		}
		return res;
	}

	if (item) {
		const isSingle = p.selectedCount <= 1;
		const isFolder = item.type === FileType.FOLDER;

		if (isSingle)
			res.push({
				label: __("Open"),
				icon: FolderOpen,
				action: () => p.onOpen(item),
			});
		if (can.write)
			res.push(
				{ label: __("Cut"), icon: Scissors, action: p.onCut },
				{ label: __("Copy"), icon: Copy, action: p.onCopy },
			);
		if (can.write && isSingle)
			res.push({
				label: __("Rename"),
				icon: Pencil,
				action: () => p.onRename(item.id),
			});
		if (can.delete)
			res.push({
				label: __("Delete"),
				icon: Trash2,
				danger: true,
				action: p.onDelete,
			});
		res.push({
			label: __("Properties"),
			icon: Info,
			action: p.onOpenProperties,
		});
		if (isSingle && !isFolder)
			res.push({
				label: __("Download"),
				icon: Download,
				action: () => p.onDownload(item),
			});
		if (can.write)
			res.push({
				label: __("Compress (Zip)"),
				icon: FileArchive,
				action: p.onZip,
			});
		if (isSingle && isFolder) res.push(pinMenuItem(item));
		if (can.write && isSingle && item.name.toLowerCase().endsWith(".zip"))
			res.push({
				label: __("Extract All (Unzip)"),
				icon: Archive,
				action: () => p.onUnzip(item.id),
			});
	} else if (p.canCreate) {
		res.push(
			{ label: __("New Folder"), icon: FolderPlus, action: p.onNewFolder },
			{ label: __("New Text Document"), icon: FileText, action: p.onNewFile },
			{
				label: __("Upload Files"),
				icon: CloudUpload,
				action: () => pickFiles(p.onUpload),
			},
		);
	}

	if (p.canPaste)
		res.push({ label: __("Paste"), icon: Clipboard, action: p.onPaste });

	return res;
}
