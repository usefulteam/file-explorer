import { createMemo, createSignal, type Accessor } from "solid-js";
import { typeLabel } from "~/utils/file-type";
import {
	FileType,
	type FileSystemItem,
	type SortField,
	type SortOrder,
} from "~/types/explorer";

export function createFileFilter(items: Accessor<FileSystemItem[]>) {
	const [searchQuery, setSearchQuery] = createSignal("");
	const [sortField, setSortField] = createSignal<SortField>("name");
	const [sortOrder, setSortOrder] = createSignal<SortOrder>("asc");

	const filteredItems = createMemo(() => {
		let result = [...items()];

		const q = searchQuery().trim().toLowerCase();
		if (q) result = result.filter((i) => i.name.toLowerCase().includes(q));

		const field = sortField();
		const direction = sortOrder() === "asc" ? 1 : -1;
		return result.sort((a, b) => {
			// Folders always come first.
			if (a.type === FileType.FOLDER && b.type !== FileType.FOLDER) return -1;
			if (a.type !== FileType.FOLDER && b.type === FileType.FOLDER) return 1;

			let comp: number;
			if (field === "name")
				comp = a.name.localeCompare(b.name, undefined, { numeric: true });
			else if (field === "size") comp = (a.size || 0) - (b.size || 0);
			else if (field === "date")
				comp = (Date.parse(a.updatedAt) || 0) - (Date.parse(b.updatedAt) || 0);
			else comp = typeLabel(a.type).localeCompare(typeLabel(b.type));

			return comp * direction;
		});
	});

	return {
		searchQuery,
		setSearchQuery,
		sortField,
		setSortField,
		sortOrder,
		setSortOrder,
		filteredItems,
	};
}
