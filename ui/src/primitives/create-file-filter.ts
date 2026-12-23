import { createMemo, createSignal, type Accessor } from "solid-js";
import { typeLabel } from "~/utils/file-type";
import {
	FileType,
	type FileSystemItem,
	type SortField,
	type SortOrder,
} from "~/types/explorer";

/**
 * @param isOrdered Whether the items come in an order of their own (latest first in "Recent"), kept
 *   until the user picks a sort order.
 */
export function createFileFilter(
	items: Accessor<FileSystemItem[]>,
	isOrdered: Accessor<boolean>,
) {
	const [searchQuery, setSearchQuery] = createSignal("");
	const [chosenField, setChosenField] = createSignal<SortField>("name");
	const [sortOrder, setSortOrder] = createSignal<SortOrder>("asc");
	const [isChosen, setIsChosen] = createSignal(false);

	/** Null while the items keep their own order. */
	const sortField = () => (isOrdered() && !isChosen() ? null : chosenField());

	const changeOrder = (order: SortOrder) => {
		setSortOrder(order);
		setIsChosen(true);
	};

	/** Sort by a field, or the other way round if that is the current one. */
	const changeSort = (field: SortField) => {
		const isSame = sortField() === field;
		setChosenField(field);
		changeOrder(isSame && sortOrder() === "asc" ? "desc" : "asc");
	};

	const filteredItems = createMemo(() => {
		let result = [...items()];

		const q = searchQuery().trim().toLowerCase();
		if (q) result = result.filter((i) => i.name.toLowerCase().includes(q));

		const field = sortField();
		if (!field) return result;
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
		changeSort,
		sortOrder,
		changeOrder,
		filteredItems,
	};
}
