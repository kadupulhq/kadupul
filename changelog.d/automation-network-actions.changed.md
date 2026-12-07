- Serve the Network list's Delete, Disable, Enable, Discover Now and Cancel
  Discovery actions through Symfony and Twig under `/automation/networks`;
  `automation_networks.php` now only forwards. The actions need the Automation
  realm, take at most 100 networks, carry a revision per network (a changed
  network answers 409 and nothing is written) and are audited. Discover Now
  shows each network's outcome on a result page. Posts of the old bulk form
  answer 409.
