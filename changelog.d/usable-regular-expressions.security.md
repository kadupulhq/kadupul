- Check every regular expression a page or command applies for validity and
  for compiling as it is applied: the log tail filter, the aggregate graph
  filter and the automation CLI no longer treat the validator's error message
  as success. The log Exclusion Regex setting is checked when it is saved, and
  its help text now shows a delimited example. The log filters match with a
  lowered backtracking limit, and a match that fails no longer shows a line an
  exclusion filter would hide.
