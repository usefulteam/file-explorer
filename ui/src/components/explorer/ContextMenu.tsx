import type { LucideIcon } from "@lucide/solid";
import { createSignal, For, onSettled, Show } from "solid-js";
import FileName from "./FileName";

export interface ContextMenuItem {
	label: string;
	icon?: LucideIcon;
	action: () => void;
	danger?: boolean;
}

interface ContextMenuProps {
	isOpen: boolean;
	position: { x: number; y: number };
	items: ContextMenuItem[];
	onClose: () => void;
	title?: string;
	isMobile: boolean;
}

const MENU_WIDTH = 220;
const ITEM_HEIGHT = 38;
const SWIPE_CLOSE_PX = 90;

export default function ContextMenu(props: ContextMenuProps) {
	// Mounting only while open gives the menu fresh state on every open, and
	// lets onSettled own the document listeners (no effect needed).
	return (
		<Show when={props.isOpen}>
			<OpenMenu {...props} />
		</Show>
	);
}

/** Locks page scrolling for as long as it is mounted. */
function ScrollLock() {
	onSettled(() => {
		document.body.style.overflow = "hidden";
		return () => {
			document.body.style.overflow = "";
		};
	});
	return null;
}

function OpenMenu(props: ContextMenuProps) {
	let menuRef: HTMLDivElement | undefined;
	const [activeIndex, setActiveIndex] = createSignal(-1);
	// Swipe-down-to-close on mobile.
	const [dragOffset, setDragOffset] = createSignal(0);
	const [isDragging, setIsDragging] = createSignal(false);
	let startY = 0;

	const runItem = (item: ContextMenuItem) => {
		item.action();
		props.onClose();
	};

	const handleKeyDown = (e: KeyboardEvent) => {
		const count = props.items.length;
		if (e.key === "Escape") {
			props.onClose();
		} else if (e.key === "ArrowDown" && count) {
			e.preventDefault();
			setActiveIndex((prev) => (prev + 1) % count);
		} else if (e.key === "ArrowUp" && count) {
			e.preventDefault();
			setActiveIndex((prev) => (prev - 1 + count) % count);
		} else if (e.key === "Enter") {
			const item = props.items[activeIndex()];
			if (item) {
				e.preventDefault();
				runItem(item);
			}
		}
	};

	const handleOutside = (event: PointerEvent) => {
		if (menuRef && !menuRef.contains(event.target as Node)) props.onClose();
	};

	onSettled(() => {
		document.addEventListener("pointerdown", handleOutside);
		document.addEventListener("keydown", handleKeyDown);
		return () => {
			document.removeEventListener("pointerdown", handleOutside);
			document.removeEventListener("keydown", handleKeyDown);
		};
	});

	const handleTouchStart = (e: TouchEvent) => {
		if (menuRef && menuRef.scrollTop <= 0) {
			startY = e.touches[0].clientY;
			setIsDragging(true);
		}
	};

	const handleTouchMove = (e: TouchEvent) => {
		if (!isDragging()) return;
		const delta = e.touches[0].clientY - startY;
		if (delta > 0) {
			if (e.cancelable && delta > 5) e.preventDefault();
			setDragOffset(delta);
		}
	};

	const handleTouchEnd = () => {
		if (!isDragging()) return;
		setIsDragging(false);
		if (dragOffset() > SWIPE_CLOSE_PX) props.onClose();
		else setDragOffset(0);
	};

	/** Keep the desktop menu inside the viewport. */
	const desktopPosition = () => {
		let { x, y } = props.position;
		const height = props.items.length * ITEM_HEIGHT + 20;
		if (x + MENU_WIDTH > window.innerWidth) x = Math.max(10, x - MENU_WIDTH);
		if (y + height > window.innerHeight) y = Math.max(10, y - height);
		return { left: `${x}px`, top: `${y}px` };
	};

	return (
		<Show
			when={props.isMobile}
			fallback={
				<div
					data-component="ContextMenu"
					ref={menuRef}
					style={desktopPosition()}
					class="fixed z-60 w-55 origin-top-left animate-in rounded-lg border border-base-border bg-main/95 py-1.5 shadow-xl backdrop-blur-sm duration-100 fade-in zoom-in-95"
					role="menu"
				>
					<For each={props.items}>
						{(item, index) => (
							<button
								type="button"
								role="menuitem"
								onMouseEnter={() => setActiveIndex(index())}
								onClick={() => runItem(item)}
								class={`flex w-full items-center gap-2.5 px-3 py-1.5 text-left text-xs transition-colors ${
									item.danger
										? "text-red-500 hover:bg-red-500/10"
										: "text-primary hover:bg-item-hover hover:text-accent"
								} ${activeIndex() === index() ? "bg-item-selected font-semibold text-accent" : ""}`}
							>
								<Show when={item.icon} keyed>
									{(Icon) => <Icon class="h-4 w-4 shrink-0" />}
								</Show>
								<span class="truncate">{item.label}</span>
							</button>
						)}
					</For>
				</div>
			}
		>
			<ScrollLock />
			<div
				data-component="ContextMenu"
				class="fixed inset-0 z-60 flex flex-col justify-end"
			>
				<div
					class="absolute inset-0 bg-black/50 backdrop-blur-xs transition-opacity"
					style={{ opacity: Math.max(0, 1 - dragOffset() / 500) }}
					onClick={() => props.onClose()}
				/>
				<div
					ref={menuRef}
					onTouchStart={handleTouchStart}
					onTouchMove={handleTouchMove}
					onTouchEnd={handleTouchEnd}
					style={{ transform: `translateY(${dragOffset()}px)` }}
					class={`relative max-h-[80vh] w-full overflow-y-auto rounded-t-2xl bg-main pb-safe shadow-2xl ${
						isDragging() ? "" : "transition-transform duration-200 ease-out"
					} ${dragOffset() === 0 ? "animate-in duration-200 slide-in-from-bottom" : ""}`}
					role="menu"
				>
					<div class="flex touch-none justify-center pt-3 pb-2">
						<div class="h-1.5 w-12 rounded-full bg-base-border" />
					</div>
					<Show when={props.title}>
						<div class="flex items-center justify-between border-b border-base-border px-4 pb-2.5">
							<FileName
								name={props.title!}
								class="text-sm font-semibold text-primary"
							/>
						</div>
					</Show>
					<div class="space-y-1 p-2">
						<For each={props.items}>
							{(item, index) => (
								<button
									type="button"
									role="menuitem"
									onClick={() => runItem(item)}
									class={`flex w-full items-center gap-3 rounded-lg px-4 py-3 text-left text-sm transition-colors ${
										item.danger
											? "text-red-500 hover:bg-red-500/10"
											: "text-primary hover:bg-item-hover"
									} ${activeIndex() === index() ? "bg-item-selected ring-1 ring-accent ring-inset" : ""}`}
								>
									<Show when={item.icon} keyed>
										{(Icon) => <Icon class="h-5 w-5 shrink-0" />}
									</Show>
									<span class="font-medium">{item.label}</span>
								</button>
							)}
						</For>
					</div>
				</div>
			</div>
		</Show>
	);
}
