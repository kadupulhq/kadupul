// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

//! How one new statement changes a bitemporal timeline.
//!
//! The rows believed now (recording interval still open) never overlap in
//! effective time. A statement "the value is V from T" takes effect until the
//! next moment for which there is later evidence. It never edits a believed
//! row: rows it contradicts end their recording interval, and the parts of
//! them that remain true are recorded again.
//!
//! `confirmed` is the latest time at which a source repeated a row's value.
//! Without it, a late statement about an earlier time would overrule the
//! repeated evidence that the older value still held afterwards.

/// The end of an interval that is still open.
pub(crate) const OPEN: i64 = i64::MAX;

/// A half-open effective interval `[from, to)`.
pub(crate) type Interval = (i64, i64);

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(crate) struct Covering {
    pub interval: Interval,
    pub confirmed: i64,
    /// The statement repeats this row's value.
    pub same: bool,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(crate) enum Plan {
    /// Nothing to record. `Some` moves the confirmation time forward.
    Confirm(Option<i64>),
    Record {
        /// The part of the covering row that stays true before the change.
        before: Option<Interval>,
        new: Interval,
        /// The part confirmed by evidence later than the change.
        after: Option<Interval>,
    },
}

/// Plans the statement "true from `at`" given the believed row that covers
/// `at`, or the start of the first row after it when none does.
pub(crate) fn plan(at: i64, covering: Option<Covering>, next: Option<i64>) -> Plan {
    let Some(row) = covering else {
        return Plan::Record {
            before: None,
            new: (at, next.unwrap_or(OPEN)),
            after: None,
        };
    };
    if row.same {
        return Plan::Confirm((at > row.confirmed).then_some(at));
    }
    let (from, to) = row.interval;
    let before = (from < at).then_some((from, at));
    if at < row.confirmed {
        Plan::Record {
            before,
            new: (at, row.confirmed),
            after: Some((row.confirmed, to)),
        }
    } else {
        Plan::Record {
            before,
            new: (at, to),
            after: None,
        }
    }
}

#[cfg(test)]
mod tests {
    use proptest::prelude::*;

    use super::*;

    #[derive(Debug, Clone, Copy)]
    struct Row {
        interval: Interval,
        confirmed: i64,
        value: u32,
    }

    /// Applies statements in arrival order and returns the believed rows.
    fn believe(statements: &[(i64, u32)]) -> Vec<Row> {
        let mut rows: Vec<Row> = Vec::new();
        for &(at, value) in statements {
            let index = rows
                .iter()
                .position(|r| r.interval.0 <= at && at < r.interval.1);
            let covering = index.map(|i| Covering {
                interval: rows[i].interval,
                confirmed: rows[i].confirmed,
                same: rows[i].value == value,
            });
            let next = rows.iter().map(|r| r.interval.0).filter(|f| *f > at).min();
            match plan(at, covering, next) {
                Plan::Confirm(Some(confirmed)) => {
                    if let Some(i) = index {
                        rows[i].confirmed = confirmed;
                    }
                }
                Plan::Confirm(None) => {}
                Plan::Record { before, new, after } => {
                    let old = index.map(|i| rows.remove(i));
                    if let Some(old) = old {
                        rows.extend(before.map(|interval| Row {
                            interval,
                            confirmed: interval.0,
                            ..old
                        }));
                        rows.extend(after.map(|interval| Row { interval, ..old }));
                    }
                    rows.push(Row {
                        interval: new,
                        confirmed: at,
                        value,
                    });
                }
            }
        }
        rows.sort_by_key(|r| r.interval);
        rows
    }

    fn at(rows: &[Row], time: i64) -> Option<u32> {
        rows.iter()
            .find(|r| r.interval.0 <= time && time < r.interval.1)
            .map(|r| r.value)
    }

    /// The belief by definition: the latest statement not after `time`, the
    /// last to arrive among equals.
    fn reference(statements: &[(i64, u32)], time: i64) -> Option<u32> {
        statements
            .iter()
            .enumerate()
            .filter(|(_, (at, _))| *at <= time)
            .max_by_key(|(arrival, (at, _))| (*at, *arrival))
            .map(|(_, (_, value))| *value)
    }

    #[test]
    fn a_late_statement_does_not_overrule_later_confirmation() {
        // A from 0, repeated at 50, then B learned late for 30.
        let rows = believe(&[(0, 1), (50, 1), (30, 2)]);
        assert_eq!(at(&rows, 29), Some(1));
        assert_eq!(at(&rows, 30), Some(2));
        assert_eq!(at(&rows, 50), Some(1));
        assert_eq!(at(&rows, OPEN - 1), Some(1));
    }

    proptest! {
        #[test]
        fn believed_rows_are_a_partition(
            statements in prop::collection::vec((0i64..40, 0u32..4), 1..30)
        ) {
            let rows = believe(&statements);
            prop_assert!(rows.iter().all(|r| r.interval.0 < r.interval.1));
            prop_assert!(rows.windows(2).all(|w| w[0].interval.1 == w[1].interval.0));
            prop_assert_eq!(rows.last().map(|r| r.interval.1), Some(OPEN));
        }

        #[test]
        fn the_present_value_is_always_the_latest_evidence(
            statements in prop::collection::vec((0i64..40, 0u32..4), 1..30)
        ) {
            prop_assert_eq!(
                at(&believe(&statements), OPEN - 1),
                reference(&statements, OPEN - 1)
            );
        }

        #[test]
        fn history_matches_the_definition_when_values_do_not_repeat(
            times in prop::collection::vec(0i64..40, 1..30)
        ) {
            let statements: Vec<(i64, u32)> = times.iter().copied().zip(0u32..).collect();
            let rows = believe(&statements);
            for time in -1..41 {
                prop_assert_eq!(at(&rows, time), reference(&statements, time));
            }
        }
    }
}
