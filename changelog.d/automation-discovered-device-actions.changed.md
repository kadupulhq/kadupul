- Serve the Discovered Device list's Add Device, Delete Device, Export and
  Purge through Symfony and Twig under `/automation/discovered-devices`;
  `automation_devices.php` now only forwards. The actions need the Automation
  realm, take at most 100 results, carry a revision per result and are
  audited. Purge now asks for confirmation instead of deleting on a link, and
  the export quotes its fields. Posts of the old bulk form answer 409.
