import { ChevronLeft } from "lucide-react";
import { Avatar, AvatarImage, AvatarFallback } from "@/components/ui/avatar";
import { useInitials } from "@/hooks/use-initials";

const A = "#F4B400";

export default function StudentHeader({ student, onBack }) {
    const getInitials = useInitials();

    return (
        <div className="rounded-3xl overflow-hidden border bg-gradient-to-b from-[#FFF7DD] via-[#FAF8F3] to-[#F2F2F2] dark:from-[#362e19]
    dark:via-[#24211B]
    dark:to-[#1A1A1A]

    dark:border-[#5C4A13]
    dark:shadow-[0_15px_45px_rgba(0,0,0,.05)]
    dark:text-white">
            <button
                onClick={onBack}
                className="flex items-center ml-3 mt-5  justify-center w-10 h-10 rounded-full bg-[#ffc801] hover:bg-[#ffc801]/50 text-[#080808] transition-all duration-300"
            >
                <ChevronLeft size={25} />
            </button>

            {/* Info */}
            <div className="flex gap-8 px-8 py-8">
                <div className="flex-1">
                    {/* Avatar */}
                    <div className="mt-7">
                        <div className="h-32 w-32 mb-2 overflow-hidden rounded-full border border-black ">
                            <Avatar className="h-32 w-32 border border-neutral-200">
                                <AvatarImage
                                    src={student.avatar}
                                    alt={student.name}
                                    className="object-cover"
                                />

                                <AvatarFallback className="bg-[#F4B400] text-black text-3xl font-bold ">
                                    {getInitials(student.name)}
                                </AvatarFallback>
                            </Avatar>                        </div>
                    </div>
                    <div>

                        <h2 className="text-3xl font-bold text-gray-900  dark:text-white">
                            {student.name}
                        </h2>

                        <p className="mt-1 text-gray-500 dark:text-gray-400">
                            {student.email}
                        </p>

                        <div className="flex items-center gap-2 mt-4">
                            <span className="text-sm text-gray-500 dark:text-gray-400">
                                Promo {student.promo} • {student.type} {student.class}
                            </span>

                            <span className="w-1 h-1 rounded-full bg-gray-300" />

                            <span
                                className="px-3 py-1 rounded-full text-xs font-semibold text-black  "
                                style={{ background: A }}
                            >
                                {student.status}
                            </span>
                        </div>
                    </div>


                </div>
            </div>


        </div>


    );
}
