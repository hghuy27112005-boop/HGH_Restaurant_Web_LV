const OPEN_HOUR = 7;
const CLOSE_HOUR = 22;

export function preparationMinutesForPortions(portions = 0) {
    const count = Math.max(0, Number(portions) || 0);
    return count > 0 ? 20 + (10 * count) : 0;
}

export function earliestPreparationStart(now = new Date()) {
    const start = new Date(now);
    const opening = new Date(start);
    opening.setHours(OPEN_HOUR, 0, 0, 0);
    const closing = new Date(start);
    closing.setHours(CLOSE_HOUR, 0, 0, 0);

    if (start < opening) return opening;
    if (start >= closing) {
        opening.setDate(opening.getDate() + 1);
        return opening;
    }
    return start;
}

export function earliestBookingArrival(now, preparationMinutes = 0) {
    let prepStart = earliestPreparationStart(now);
    let arrival = new Date(prepStart.getTime() + Math.max(0, preparationMinutes) * 60000);
    const closing = new Date(prepStart);
    closing.setHours(CLOSE_HOUR, 0, 0, 0);
    if (arrival > closing) {
        prepStart = new Date(prepStart);
        prepStart.setDate(prepStart.getDate() + 1);
        prepStart.setHours(OPEN_HOUR, 0, 0, 0);
        arrival = new Date(prepStart.getTime() + Math.max(0, preparationMinutes) * 60000);
    }
    return arrival;
}

export function earliestBookingArrivalForDate(now, bookingDate, preparationMinutes = 0) {
    const [year, month, day] = String(bookingDate).split('-').map(Number);
    const prepStart = new Date(year, month - 1, day, OPEN_HOUR, 0, 0, 0);
    if (prepStart.getFullYear() === now.getFullYear()
        && prepStart.getMonth() === now.getMonth()
        && prepStart.getDate() === now.getDate()
        && now > prepStart) {
        prepStart.setTime(now.getTime());
    }

    const arrival = new Date(prepStart.getTime() + Math.max(0, preparationMinutes) * 60000);
    return new Date(Math.ceil(arrival.getTime() / 60000) * 60000);
}
