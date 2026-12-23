import type { LucideIcon } from "@lucide/solid";
import {
	Code,
	File,
	FileText,
	Film,
	Folder,
	Image as ImageIcon,
	Music,
} from "@lucide/solid";
import { dynamicComponent } from "solid-js";
import { FileType } from "~/types/explorer";

const ICONS: Record<FileType, { icon: LucideIcon; color: string }> = {
	[FileType.FOLDER]: {
		icon: Folder,
		color: "text-yellow-500 fill-yellow-500/20",
	},
	[FileType.IMAGE]: { icon: ImageIcon, color: "text-purple-500" },
	[FileType.TEXT]: { icon: FileText, color: "text-blue-500" },
	[FileType.CODE]: { icon: Code, color: "text-green-600" },
	[FileType.VIDEO]: { icon: Film, color: "text-red-500" },
	[FileType.AUDIO]: { icon: Music, color: "text-pink-500" },
	[FileType.UNKNOWN]: { icon: File, color: "text-gray-500" },
};

export const fileIconFor = (type: FileType) =>
	ICONS[type] ?? ICONS[FileType.UNKNOWN];

export default function FileIcon(props: { type: FileType; class?: string }) {
	const entry = () => fileIconFor(props.type);
	const Icon = dynamicComponent(() => entry().icon);
	return (
		<span
			data-component="FileIcon"
			class="inline-flex items-center justify-center"
		>
			<Icon class={`${props.class ?? "h-6 w-6"} ${entry().color}`} />
		</span>
	);
}
