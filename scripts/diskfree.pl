#!/usr/bin/env perl

delete @ENV{qw(PATH)};
$ENV{PATH} = '/usr/bin:/bin:/usr/sbin:/sbin:/usr/local/bin:/usr/local/sbin';

#
# Get the OS name
#
my $osname = "$^O";

my @df = ('df');

if ($osname =~ 'freebsd') {
  # FreeBSD have other parameters
  push @df, '-k', '-P';
} else {
  push @df, '--block-size=1024', '-P';
}

# pass the argument to df directly, never through a shell
push @df, '--', $ARGV[0] if defined $ARGV[0] && $ARGV[0] ne '';

open(PROCESS, '-|', @df) or exit;
foreach (<PROCESS>) {
	next if $_ =~ /Filesystem/;
	if ($_ =~ /(\Q$ARGV[0]\E)(.* )(.*[0-9])(.* )(.*[0-9])(.* )(.*[0-9])(.* )(.*[0-9])%(.* )/) {
		print "megabytes:$7 percent:$9";
	}
}
close(PROCESS);
