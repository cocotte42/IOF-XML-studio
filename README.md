Project for manipulate IOF-XML files.
   1) A tool to generate an file as input for regiter entries in MeOS. It take files as input, you choose the base and link fields with others files with priority.
   Ex : Import 4 files :
      Base.csv with Name, Firstname, Course, Sex.
      Federal Database as XML
      List of lending chip as CSV with name and firstname.
   Then link base.cvs and xml with Name and Firstname, base.csv and the lending chip CSV with Name and FirstName
   
   You can now generate a new IOF-XML file with all the person in base.csv, completed by chip in federal base or in the lending CSV if not in the federal xml.
   You can also generate the category from the course name concantenate with the sex.
   
   2) To come ...
