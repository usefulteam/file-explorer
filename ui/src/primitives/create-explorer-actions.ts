import { fileService } from "~/services/file-service";
import { notifyError } from "~/services/notify";
import { FileType, type FileSystemItem } from "~/types/explorer";

interface ExplorerActionsOptions {
	selectedIds: () => string[];
	setSelectedIds: (ids: string[]) => void;
	navigate: (id: string) => void;
	setPreviewItem: (item: FileSystemItem | null) => void;
	mutate: (run: () => Promise<unknown>) => Promise<void>;
}

export function createExplorerActions(options: ExplorerActionsOptions) {
	const handleOpen = (item: FileSystemItem) => {
		if (item.type === FileType.FOLDER) {
			options.navigate(item.id);
			options.setSelectedIds([]);
		} else {
			fileService.trackActivity(item.id);
			options.setPreviewItem(item);
		}
	};

	const handleDelete = async (ids: string[]) => {
		options.setSelectedIds([]);
		await options.mutate(() => fileService.deleteItems(ids));
	};

	const handleZip = async () => {
		const ids = options.selectedIds();
		if (ids.length === 0) return;
		options.setSelectedIds([]);
		await options.mutate(() => fileService.zipItems(ids));
	};

	const handleUnzip = async (id: string) => {
		options.setSelectedIds([]);
		await options.mutate(() => fileService.unzipItem(id));
	};

	const handleDownload = (item: FileSystemItem) =>
		void fileService.download(item).catch(notifyError);

	return { handleOpen, handleDelete, handleZip, handleUnzip, handleDownload };
}
