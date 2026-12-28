
import { useState, useEffect } from "react";
import Activitywakatime from "./partials/student-profile/Activitywakatime";
import StudentHeader from "./partials/student-profile/StudentHeader";



export default function StudentProfile({ student, onBack }) {
    const [waka, setWaka] = useState(null);
    const activity = Array.isArray(waka) ? waka : [];

    useEffect(() => {
        if (!student.id) return;

        fetch(`/wakatime/${student.id}`, {
            headers: { Accept: 'application/json' },
        })
            .then((res) => (res.ok ? res.json() : null))
            .then(setWaka)
            .catch(() => setWaka(null));

    }, [student.id]);

    const monthLabels = [
        { name: "Jul", week: 0 },
        { name: "Aug", week: 4 },
        { name: "Sep", week: 8 },
        { name: "Oct", week: 13 },
        { name: "Nov", week: 17 },
        { name: "Dec", week: 22 },
        { name: "Jan", week: 26 },
        { name: "Feb", week: 31 },
        { name: "Mar", week: 35 },
        { name: "Apr", week: 40 },
        { name: "May", week: 44 },
        { name: "Jun", week: 49 },
    ];


    const heatColor = (level) => {
        switch (level) {
            case 0: return "#F5F5F4";
            case 1: return "#FEF3C7";
            case 2: return "#FCD34D";
            case 3: return "#F4B400";
            case 4: return "#B45309";
            default: return "#F5F5F4";
        }
    };

    const startDate = activity.length > 0 ? new Date(activity[0].date) : new Date();

    function getLevel(seconds) {
        if (!seconds || seconds === 0) return 0;
        if (seconds < 1800) return 1;
        if (seconds < 3600) return 2;
        if (seconds < 7200) return 3;
        return 4;
    }

    const grid = activity.map((day) => {
        const diffDays = Math.floor(
            (new Date(day.date) - startDate) / (1000 * 60 * 60 * 24)
        );
        return {
            ...day,
            col: Math.floor(diffDays / 7),
            row: new Date(day.date).getDay(),
            level: getLevel(day.seconds),
        };
    });

    return (

        <div className="flex flex-col gap-8 pb-16 mt-8 px-2 md:px-4 lg:px-8 ">

            <StudentHeader student={student} onBack={onBack} />

            {activity.length > 0 && (
                <Activitywakatime
                    grid={grid}
                    monthLabels={monthLabels}
                    heatColor={heatColor}
                />
            )}

        </div>
    );
}
