- Stop at a CDEF or VDEF that includes itself through another one when
  rendering a graph, and at a CDEF cycle when exporting a template; export
  now resolves more than one level of CDEF inheritance and lists each CDEF
  after the CDEFs it includes.
