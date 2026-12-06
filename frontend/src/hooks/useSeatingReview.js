import { useEffect, useState } from 'react';
import { seatingAPI } from '../services/api';

export default function useSeatingReview({ date, startTime, endTime, orderId, portionCount = 0, preferences, selected, revision = 0 }) {
    const [attempt, setAttempt] = useState(0);
    const [state, setState] = useState({ key: '', busy: false, error: false, result: null });
    const enabled = selected.length > 0 && Number.isInteger(Number(preferences.guest_count)) && preferences.guest_count >= 1 && preferences.guest_count <= 40;
    const key = JSON.stringify({ date, startTime, endTime, orderId, portionCount, preferences, selected, revision, attempt });
    useEffect(() => {
        if (!enabled) return undefined;
        let active = true;
        const controller = new AbortController();
        setState({ key, busy: true, error: false, result: null });
        const timer = setTimeout(() => {
            seatingAPI.review({ ...preferences, tables: selected, date, start_time: startTime, end_time: endTime, order_id: orderId, portion_count: portionCount }, { signal: controller.signal })
                .then(({ data }) => { if (active) setState({ key, busy: false, error: false, result: data }); })
                .catch(() => { if (active) setState({ key, busy: false, error: true, result: null }); });
        }, 850);
        return () => { active = false; clearTimeout(timer); controller.abort(); };
    }, [key, enabled]);
    const current = enabled && state.key === key;
    return { busy: enabled && (!current || state.busy), error: current && state.error,
        result: current ? state.result : null, blocked: current && state.result?.allowed === false,
        retry: () => setAttempt((value) => value + 1) };
}
