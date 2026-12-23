import { ArrowDown, ArrowUp } from "@lucide/solid";
import { Show } from "solid-js";
import type { SortField, SortOrder } from "~/types/explorer";
import { __ } from "~/services/i18n";

/**
 * Column template shared by the header and every details row, so columns line up.
 * Rows: icon, name, [date], [type], [size]; the header's Name spans the icon + name columns.
 */
export const DETAILS_COLUMNS =
	"grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 sm:grid-cols-[auto_minmax(0,3fr)_minmax(0,1fr)_6rem] md:grid-cols-[auto_minmax(0,3fr)_minmax(0,1fr)_minmax(0,1fr)_6rem]";

interface FileListHeaderProps {
	sortField: SortField;
	sortOrder: SortOrder;
	onSortChange: (field: SortField) => void;
}

export default function FileListHeader(props: FileListHeaderProps) {
	const SortIcon = (iconProps: { field: SortField }) => (
		<Show
			when={props.sortField === iconProps.field}
			fallback={<ArrowUp class="h-3 w-3 opacity-0 group-hover:opacity-30" />}
		>
			<Show
				when={props.sortOrder === "asc"}
				fallback={<ArrowDown class="h-3 w-3 text-accent" />}
			>
				<ArrowUp class="h-3 w-3 text-accent" />
			</Show>
		</Show>
	);

	return (
		<div
			data-component="FileListHeader"
			class={`sticky top-0 z-20 ${DETAILS_COLUMNS} items-center border-b border-base-border bg-sidebar px-4.5 py-2 text-xs font-bold text-secondary select-none`}
		>
			<div
				class="group col-span-2 flex cursor-pointer items-center gap-1 hover:text-accent"
				onClick={() => props.onSortChange("name")}
			>
				<span>{__("Name")}</span>
				<SortIcon field="name" />
			</div>
			<div
				class="group hidden cursor-pointer items-center gap-1 hover:text-accent md:flex"
				onClick={() => props.onSortChange("date")}
			>
				<span>{__("Date Modified")}</span>
				<SortIcon field="date" />
			</div>
			<div
				class="group hidden cursor-pointer items-center gap-1 hover:text-accent sm:flex"
				onClick={() => props.onSortChange("type")}
			>
				<span>{__("Type")}</span>
				<SortIcon field="type" />
			</div>
			<div
				class="group hidden cursor-pointer items-center justify-end gap-1 text-right hover:text-accent sm:flex"
				onClick={() => props.onSortChange("size")}
			>
				<span>{__("Size")}</span>
				<SortIcon field="size" />
			</div>
		</div>
	);
}
