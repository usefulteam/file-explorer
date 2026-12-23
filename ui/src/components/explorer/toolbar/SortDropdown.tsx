import { ArrowUpDown, Check } from "@lucide/solid";
import { createSignal, For, Show } from "solid-js";
import type { SortField, SortOrder } from "~/types/explorer";
import ToolbarButton from "./ToolbarButton";
import { __ } from "~/services/i18n";

interface SortDropdownProps {
	sortField: SortField | null;
	sortOrder: SortOrder;
	onSortChange: (field: SortField) => void;
	onOrderChange: (order: SortOrder) => void;
}

export const SORT_FIELDS: { field: SortField; label: string }[] = [
	{ field: "name", label: __("Name") },
	{ field: "date", label: __("Date modified") },
	{ field: "type", label: __("Type") },
	{ field: "size", label: __("Size") },
];

const SORT_ORDERS: { order: SortOrder; label: string }[] = [
	{ order: "asc", label: __("Ascending") },
	{ order: "desc", label: __("Descending") },
];

const OPTION_CLASS =
	"hover:bg-item-hover text-primary flex items-center justify-between px-3 py-1.5 text-left transition-colors";
const HEADING_CLASS =
	"text-secondary px-3 py-1 text-[11px] font-semibold tracking-wider uppercase";

export default function SortDropdown(props: SortDropdownProps) {
	const [isOpen, setIsOpen] = createSignal(false);

	return (
		<div data-component="SortDropdown" class="relative">
			<ToolbarButton
				icon={ArrowUpDown}
				label={__("Sort")}
				onClick={() => setIsOpen(!isOpen())}
				active={isOpen()}
			/>

			<Show when={isOpen()}>
				<div
					class="fixed inset-0 z-20 cursor-default"
					onClick={() => setIsOpen(false)}
				/>

				<div class="absolute top-full left-0 z-30 mt-1.5 flex w-48 animate-in flex-col rounded-lg border border-base-border bg-main py-1.5 text-sm shadow-xl duration-100 fade-in zoom-in-95">
					<div class={HEADING_CLASS}>{__("Sort By")}</div>
					<For each={SORT_FIELDS}>
						{({ field, label }) => (
							<button
								type="button"
								onClick={() => {
									props.onSortChange(field);
									setIsOpen(false);
								}}
								class={OPTION_CLASS}
							>
								<span>{label}</span>
								<Show when={props.sortField === field}>
									<Check class="h-4 w-4 text-accent" />
								</Show>
							</button>
						)}
					</For>

					<div class="my-1.5 h-px bg-base-border" />

					<div class={HEADING_CLASS}>{__("Order")}</div>
					<For each={SORT_ORDERS}>
						{({ order, label }) => (
							<button
								type="button"
								onClick={() => {
									props.onOrderChange(order);
									setIsOpen(false);
								}}
								class={OPTION_CLASS}
							>
								<span>{label}</span>
								<Show when={props.sortOrder === order}>
									<Check class="h-4 w-4 text-accent" />
								</Show>
							</button>
						)}
					</For>
				</div>
			</Show>
		</div>
	);
}
