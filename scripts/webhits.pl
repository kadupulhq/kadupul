#!/usr/bin/env perl

delete @ENV{qw(PATH)};
$ENV{PATH} = '/usr/bin:/bin:/usr/sbin:/sbin:/usr/local/bin:/usr/local/sbin';

if ($ARGV[0] eq "") {
	$log_path = "/var/log/httpd/access_log";
}else{
	$log_path = $ARGV[0];
}

# a stored path may be quoted, as it had to be when a shell read it
$log_path =~ s/\A(["'])(.*)\1\z/$2/s;

# pass the path to wc directly, never through a shell
open(PROCESS, '-|', 'wc', '-l', '--', $log_path) or exit;
$webhits = <PROCESS>;
close(PROCESS);
$webhits =~ s/[\s]*([0-9]+).*//;

print $1;
