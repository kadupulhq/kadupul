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
//! Every time at which a source repeated a row's value is evidence of its own.
//! A late statement about an earlier time holds only until the next such
//! time, however many repeats followed it. `confirmed`, the latest of them, is
//! kept in the row, so that a repeat which arrives in order costs no search.

/// The end of an interval that is still open.
pub(crate) const OPEN: i64 = i64::MAX;

/// A half-open effective interval `[from, to)`.
pub(crate) type Interval = (i64, i64);

/// The believed row that covers the time of a statement.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(crate) struct Covering {
    pub interval: Interval,
    pub confirmed: i64,
    /// The statement repeats this row's value.
    pub same: bool,
    /// The repeats nearest to the statement on either side, when there are
    /// any besides the row's own start and `confirmed`. They matter only
    /// when [`Self::needs_repeats`] says so.
    pub repeats: Repeats,
}

/// The latest repeat before, and the first repeat after, some time.
#[derive(Debug, Clone, Copy, Default, PartialEq, Eq)]
pub(crate) struct Repeats {
    pub before: Option<i64>,
    pub after: Option<i64>,
}

impl Covering {
    /// Whether the plan for a statement at `at` depends on the older repeats.
    /// It does not for a statement that arrives in order.
    pub fn needs_repeats(&self, at: i64) -> bool {
        !self.same && at <= self.confirmed && self.confirmed > self.interval.0
    }
}

/// A part of a believed row that stays true beside a change.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(crate) struct Part {
    pub interval: Interval,
    pub confirmed: i64,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(crate) enum Plan {
    /// No new row.
    Confirm {
        /// Moves the row's confirmation time forward to this.
        latest: Option<i64>,
        /// Another time to keep among the row's older repeats.
        remember: Option<i64>,
    },
    Record {
        /// The part of the covering row that stays true before the change.
        before: Option<Part>,
        new: Interval,
        /// The part that later evidence repeated.
        after: Option<Part>,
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
    let (from, to) = row.interval;
    if row.same {
        let (latest, remember) = if at > row.confirmed {
            (Some(at), (row.confirmed > from).then_some(row.confirmed))
        } else {
            (None, (from < at && at < row.confirmed).then_some(at))
        };
        return Plan::Confirm { latest, remember };
    }
    let before = (from < at).then(|| Part {
        interval: (from, at),
        confirmed: if row.confirmed < at {
            row.confirmed
        } else {
            row.repeats.before.unwrap_or(from).max(from)
        },
    });
    if at >= row.confirmed {
        return Plan::Record {
            before,
            new: (at, to),
            after: None,
        };
    }
    let resumes = row
        .repeats
        .after
        .map_or(row.confirmed, |t| t.min(row.confirmed));
    Plan::Record {
        before,
        new: (at, resumes),
        after: Some(Part {
            interval: (resumes, to),
            confirmed: row.confirmed,
        }),
    }
}

#[cfg(test)]
mod tests {
    use std::collections::BTreeSet;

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
        let mut repeats = BTreeSet::new();
        for &(at, value) in statements {
            let index = rows
                .iter()
                .position(|r| r.interval.0 <= at && at < r.interval.1);
            let covering = index.map(|i| {
                let mut covering = Covering {
                    interval: rows[i].interval,
                    confirmed: rows[i].confirmed,
                    same: rows[i].value == value,
                    repeats: Repeats::default(),
                };
                if covering.needs_repeats(at) {
                    covering.repeats = Repeats {
                        before: repeats.range(..at).next_back().copied(),
                        after: repeats.range(at + 1..).next().copied(),
                    };
                    repeats.remove(&at);
                }
                covering
            });
            let next = rows.iter().map(|r| r.interval.0).filter(|f| *f > at).min();
            match plan(at, covering, next) {
                Plan::Confirm { latest, remember } => {
                    if let (Some(i), Some(latest)) = (index, latest) {
                        rows[i].confirmed = latest;
                    }
                    repeats.extend(remember);
                }
                Plan::Record { before, new, after } => {
                    if let Some(old) = index.map(|i| rows.remove(i)) {
                        rows.extend([before, after].into_iter().flatten().map(|part| Row {
                            interval: part.interval,
                            confirmed: part.confirmed,
                            ..old
                        }));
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

    #[test]
    fn a_late_statement_ends_at_the_next_repeat_whatever_came_after_it() {
        // 1 from 10, repeated at 50, 2 from 80, then 3 learned late for 30.
        let rows = believe(&[(10, 1), (50, 1), (80, 2), (30, 3)]);
        let seen = [15, 35, 55, 85].map(|t| at(&rows, t));
        assert_eq!(seen, [Some(1), Some(3), Some(1), Some(2)]);
        // The repeat at 50 counts although the one at 70 is later.
        let rows = believe(&[(10, 1), (50, 1), (70, 1), (30, 3)]);
        assert_eq!(at(&rows, 55), Some(1));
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
        fn history_matches_the_definition(
            statements in prop::collection::vec((0i64..40, 0u32..4), 1..40)
        ) {
            let rows = believe(&statements);
            for time in -1..41 {
                prop_assert_eq!(at(&rows, time), reference(&statements, time), "at {}", time);
            }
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
