- Clear Sonar code smells in the shared page script `include/layout.js` only
  in functions that the browser and unit tests execute; untested functions keep
  their previous code. Behaviour is unchanged.
