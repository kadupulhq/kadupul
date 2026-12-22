- Serve data source, graph, graph item and graph creation workflows through
  Symfony controllers and Twig templates, with revision-checked confirmation
  forms and Symfony CSRF tokens. `data_sources.php`, `graphs.php`,
  `graphs_items.php` and `graphs_new.php` are now compatibility forwarders.
  A data source whose minimum or maximum is not valid is refused as a whole;
  the old page left out the item and saved the rest.
