- Serve data source, graph, graph item and graph creation workflows through
  Symfony controllers and Twig templates, with revision-checked confirmation
  forms and Symfony CSRF tokens. `data_sources.php`, `graphs.php`,
  `graphs_items.php` and `graphs_new.php` are now compatibility forwarders.
  A data source whose minimum or maximum is not valid is refused as a whole;
  the old page left out the item and saved the rest.
- The data source pages no longer run the plugin hooks that print legacy HTML or
  add actions: `data_source_action_array`, `data_source_action_prepare`,
  `data_source_action_execute`, `data_sources_table`, `data_source_edit_top` and
  `data_source_edit_bottom`. `data_source_action_bottom` still runs after each
  bulk action.
- The graph pages and New Graphs no longer run the plugin hooks
  `graphs_action_array`, `graphs_action_prepare`, `graphs_action_execute`,
  `graphs_item_array`, `graph_edit_after` and `graphs_new_top_links`.
  `graphs_action_bottom` still runs after each bulk action.
- An aggregate that is created from selected graphs totals every item that can be
  totaled and uses no color templates. The old form asked for each item. Change
  the items afterwards on the Items tab of the aggregate graph.
